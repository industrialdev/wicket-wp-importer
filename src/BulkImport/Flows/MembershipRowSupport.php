<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Flows;

use Wicket_Memberships\Membership_Bundle;
use Wicket_Memberships\Membership_Bundle_Config;
use Wicket_Memberships\Membership_Tier;
use Wicket_Memberships\Wicket_Memberships;
use WicketImporter\BulkImport\MembershipResult;
use WicketImporter\Services\Logger;

/**
 * Shared pieces of the membership-export flows (org, individual) and the
 * bundle-member path used by the member flow.
 *
 * Mirrors the private helpers of wicket-wp-memberships' Import_Controller
 * (get_tier_by_id, get_status, local_membership_exists, create_bundle_member,
 * the subscription-on-import option rule) once, so the org and individual
 * processors cannot drift from each other.
 */
final class MembershipRowSupport
{
    /**
     * Tier shape used by the membership mapping, mirroring the memberships
     * controller's get_tier_by_id(). Returns null for an unsupported renewal
     * type or a tier whose config is missing.
     *
     * @return array{tier_uuid:string, renewal_type:string, next_tier:int, next_tier_form_page_id:int, next_tier_subscription_renewal:bool, early_renew_days:int, grace_period_days:int, period_type:string, period_count:int}|null
     */
    public static function tierShape(Membership_Tier $tier, int $tierPostId): ?array
    {
        $renewalType = (string) $tier->get_tier_renewal_type();
        $shape = [
            'tier_uuid' => (string) $tier->get_mdp_tier_uuid(),
            'renewal_type' => $renewalType,
            'next_tier' => 0,
            'next_tier_form_page_id' => 0,
            'next_tier_subscription_renewal' => false,
            'early_renew_days' => 0,
            'grace_period_days' => 0,
            'period_type' => '',
            'period_count' => 0,
        ];

        if ($renewalType === 'current_tier' || $renewalType === 'sequential_logic') {
            $shape['next_tier'] = (int) $tier->get_next_tier_id();
        } elseif ($renewalType === 'form_flow') {
            $shape['next_tier_form_page_id'] = (int) $tier->get_next_tier_form_page_id();
        } elseif ($renewalType === 'subscription') {
            $shape['next_tier_subscription_renewal'] = true;
            // Self reference, as the memberships controller sets it.
            $shape['next_tier'] = $tierPostId;
        } else {
            return null;
        }

        $config = $tier->get_config();
        if (!$config) {
            return null;
        }

        $period = $config->get_period_data();
        $shape['early_renew_days'] = (int) $config->get_renewal_window_days();
        $shape['grace_period_days'] = (int) $config->get_late_fee_window_days();
        $shape['period_type'] = (string) ($period['period_type'] ?? '');
        $shape['period_count'] = (int) ($period['period_count'] ?? 0);

        return $shape;
    }

    /**
     * Derive status from the date window: the grace window (ends_at to
     * expires_at) imports as active, not grace_period — same rule as the
     * memberships controller's get_status().
     */
    public static function deriveStatus(string $startsAt, string $endsAt, string $expiresAt): ?string
    {
        $start = strtotime($startsAt);
        $end = strtotime($endsAt);
        $expires = strtotime($expiresAt);
        if ($start === false || $end === false || $expires === false) {
            return null;
        }

        $now = time();
        if ($now >= $start && $now < $end) {
            return Wicket_Memberships::STATUS_ACTIVE;
        }
        if ($now >= $end && $now < $expires) {
            return Wicket_Memberships::STATUS_ACTIVE;
        }
        if ($start > $now) {
            return Wicket_Memberships::STATUS_DELAYED;
        }
        if ($end < $now) {
            return Wicket_Memberships::STATUS_EXPIRED;
        }

        return null;
    }

    /**
     * True when a local membership post already carries this MDP membership UUID.
     */
    public static function localMembershipExists(string $wicketUuid): bool
    {
        $query = new \WP_Query([
            'post_type'      => \Wicket_Memberships\Helper::get_membership_cpt_slug(),
            'post_status'    => 'any',
            'meta_query'     => [
                [
                    'key'     => 'membership_wicket_uuid',
                    'value'   => $wicketUuid,
                    'compare' => '=',
                ],
            ],
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]);

        return $query->have_posts();
    }

    /**
     * Parse a CSV cell as a boolean the way a human writes it ("false"/"no" are
     * false, unlike PHP's !empty() which treats every non-empty string as true).
     */
    public static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The canonical membership-import subscription rule: only an ACTIVE
     * membership gets a renewal subscription, and only when the memberships
     * plugin option says "every membership" or (default) the tier renews via
     * subscription.
     */
    public static function shouldCreateRenewalSubscription(string $status, bool $tierRenewsBySubscription): bool
    {
        if ($status !== Wicket_Memberships::STATUS_ACTIVE) {
            return false;
        }

        $options = get_option('wicket_membership_plugin_options');
        $options = is_array($options) ? $options : [];
        $createAll = !empty($options['wicket_mship_import_create_subscriptions']);
        $createTierOnly = isset($options['wicket_mship_import_create_subscriptions_tier_only'])
            ? !empty($options['wicket_mship_import_create_subscriptions_tier_only'])
            : true;

        return $createAll || ($createTierOnly && $tierRenewsBySubscription);
    }

    /**
     * Create a member membership THROUGH its bundle (row carries a bundle UUID).
     * Mirrors Import_Controller::create_bundle_member: bundle lookup by MDP UUID,
     * tier-eligibility gate, parent product_id plus variation_id passed
     * separately (the bundle provisioner validates product_id against the
     * tier's parent ids), and start_date_override anchored to the bundle's own
     * start for an ended historical bundle.
     *
     * @param array<string,mixed> $person Person payload forwarded to the post-create hook.
     * @param array<string,mixed> $row    Original CSV row.
     */
    public static function createBundleMember(
        int $userId,
        int $tierPostId,
        string $bundleUuid,
        array $person,
        array $row,
        int $stagingId,
        ?Logger $logger = null,
        string $flow = 'member',
        ?string $startDateOverride = null
    ): MembershipResult {
        $bundlePostId = self::findBundlePostId($bundleUuid);
        if ($bundlePostId === 0) {
            return MembershipResult::failed(sprintf(
                'Membership Bundle not found for Membership_Bundle_UUID#%s. Import bundles before members.',
                $bundleUuid
            ));
        }

        $bundle = new Membership_Bundle($bundlePostId);

        if (!Membership_Bundle_Config::is_tier_eligible_for_bundle($bundle, $tierPostId)) {
            return MembershipResult::skipped(sprintf(
                'Skipped: membership tier is not eligible for this bundle configuration. Membership_Bundle_UUID#%s',
                $bundleUuid
            ));
        }

        $tier = new Membership_Tier($tierPostId);
        $products = $tier->get_products_data();
        if (empty($products)) {
            return MembershipResult::failed('Membership tier has no products configured.');
        }

        $entry = $products[0];
        $productId = (int) ($entry['product_id'] ?? 0);
        $variationId = !empty($entry['variation_id']) ? (int) $entry['variation_id'] : null;
        if ($productId <= 0 && $variationId !== null) {
            $productId = $variationId;
        }

        // Start date: an export row's explicit CSV starts_at wins (migration
        // rows carry their own dates). Otherwise, historical bundles:
        // add_member()'s start-date resolver refuses a bundle that has already
        // ended (bundle_ended), so anchor the member to the bundle's own start;
        // live/future bundles keep the normal dynamic resolution.
        $startOverride = $startDateOverride;
        if ($startOverride === null) {
            $dates = $bundle->get_dates();
            if (is_array($dates) && !empty($dates['starts_at']) && !empty($dates['ends_at'])) {
                $now = new \DateTime('now', new \DateTimeZone('UTC'));
                $bundleEnd = new \DateTime((string) $dates['ends_at'], new \DateTimeZone('UTC'));
                if ($now > $bundleEnd) {
                    $startOverride = (string) $dates['starts_at'];
                }
            }
        }

        $result = $bundle->add_member(
            user_id: $userId,
            tier_post_id: $tierPostId,
            product_id: $productId,
            variation_id: $variationId,
            start_date_override: $startOverride,
            skip_status_guard: true
        );

        if (is_wp_error($result)) {
            return MembershipResult::failed('Bundle member creation failed: ' . $result->get_error_message());
        }

        $membershipId = (int) $result;
        $wicketUuid = (string) get_post_meta($membershipId, 'membership_wicket_uuid', true);

        // The bundle owns the subscription; no standalone subscription action.
        // The member flow keeps its established hook (client extensions hook
        // it); the export flows fire their own flow-scoped hook so a member
        // listener (e.g. a Bar ID minter) is never triggered for them.
        $hook = $flow === 'member'
            ? 'wicket_import_post_membership_create'
            : sprintf('wicket_import_post_%s_membership_create', $flow);
        try {
            do_action($hook, $membershipId, $person, $row, $stagingId);
        } catch (\Throwable $e) {
            $logger?->warning(sprintf('%s handler threw after bundle member creation; the row stays created.', $hook), [
                'error' => $e->getMessage(),
            ]);
        }

        return MembershipResult::created($membershipId, $wicketUuid);
    }

    /**
     * Resolve a bundle post ID by its MDP UUID meta (0 when not imported yet).
     */
    public static function findBundlePostId(string $mdpUuid): int
    {
        if ($mdpUuid === '') {
            return 0;
        }

        $query = new \WP_Query([
            'post_type'      => \Wicket_Memberships\Helper::get_membership_bundle_cpt_slug(),
            'post_status'    => 'any',
            'meta_query'     => [
                [
                    'key'     => 'membership_bundle_mdp_uuid',
                    'value'   => $mdpUuid,
                    'compare' => '=',
                ],
            ],
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]);

        return $query->have_posts() ? (int) $query->posts[0] : 0;
    }
}
