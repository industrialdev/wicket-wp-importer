<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Flows;

use Wicket_Memberships\Membership_Controller;
use Wicket_Memberships\Membership_Tier;
use Wicket_Memberships\Utilities;
use Wicket_Memberships\Wicket_Memberships;
use WicketImporter\BulkImport\Subscriptions\RowProcessor;
use WicketImporter\BulkImport\Subscriptions\RowResult;
use WicketImporter\Services\Logger;
use WicketImporter\WicketImporter as Plugin;

/**
 * The individual-membership export flow RowProcessor (flow 'individual').
 *
 * One staged row = one individual membership CPT built from an EXISTING MDP
 * membership UUID, tier UUID and explicit dates (the CSV is an MDP export;
 * the MDP record is the source of truth). Mirrors
 * wicket-wp-memberships' Import_Controller::create_individual_memberships():
 *  - dedup by Person_Membership_UUID (re-run skips)
 *  - Membership_Type organization rows are skipped (org seats import through
 *    the org flow)
 *  - tier resolved by Membership_Tier_UUID; dates are explicit from the CSV
 *    (expires_at falls back to ends_at + the tier grace window)
 *  - a row carrying Membership_Bundle_UUID creates the membership THROUGH its
 *    bundle (MembershipRowSupport::createBundleMember)
 *  - Previous_External_ID triggers the delta changeover scheduling
 *  - an active membership on a subscription-renewal tier gets the canonical
 *    placeholder subscription (shared create_subscription hook,
 *    renewal_placeholder context, plugin option rules)
 *
 * Distinct from the member flow ('member'), which is the onboarding flow: it
 * resolves or creates the person in the MDP, computes dates from the tier
 * config and assigns a new MDP membership. This flow imports memberships
 * that already exist in the MDP.
 */
final class IndividualRowProcessor implements RowProcessor
{
    public function __construct(private readonly ?Logger $logger = null) {}

    public function process(array $row): RowResult
    {
        $data = $this->decode($row['raw_data'] ?? null);
        $stagingId = (int) ($row['id'] ?? 0);

        $wicketUuid = trim((string) ($data['person_membership_uuid'] ?? ''));
        if ($wicketUuid === '') {
            return RowResult::failed('Missing Person_Membership_UUID.');
        }

        if (MembershipRowSupport::localMembershipExists($wicketUuid)) {
            return RowResult::skipped(sprintf('Already exists: Wicket UUID#%s', $wicketUuid));
        }

        $membershipType = trim((string) ($data['membership_type'] ?? ''));
        if ($membershipType === '') {
            $membershipType = 'individual';
        }
        if ($membershipType === 'organization') {
            return RowResult::skipped('Skipping an Org Seat Membership.');
        }

        $tierUuid = trim((string) ($data['membership_tier_uuid'] ?? ''));
        $tierPostId = $tierUuid !== '' ? Membership_Tier::get_tier_id_by_wicket_uuid($tierUuid) : false;
        if (empty($tierPostId)) {
            return RowResult::failed(sprintf('Missing tier in plugin for Membership_Tier_UUID#%s.', $tierUuid));
        }

        $tier = new Membership_Tier((int) $tierPostId);
        if (empty($tier->tier_data)) {
            return RowResult::failed(sprintf('Tier post %d could not be loaded.', (int) $tierPostId));
        }

        $tierShape = MembershipRowSupport::tierShape($tier, (int) $tierPostId);
        if ($tierShape === null) {
            return RowResult::failed(sprintf('Tier post %d has an unsupported renewal type.', (int) $tierPostId));
        }

        $personUuid = trim((string) ($data['person_uuid'] ?? ''));
        if ($personUuid === '') {
            return RowResult::failed('Missing Person_UUID.');
        }

        $user = get_user_by('login', $personUuid);
        if (!$user) {
            $userId = wicket_create_wp_user_if_not_exist($personUuid);
            $user = $userId ? get_user_by('id', (int) $userId) : false;
        }
        if (!$user) {
            return RowResult::failed(sprintf('Could not resolve WP user for person %s.', $personUuid));
        }

        $person = ['id' => $personUuid, 'email' => $user->user_email];

        // Bundle member path: create the membership through its bundle so it
        // gets the bundle's dates/status and the bundle subscription line item.
        // The row's explicit starts_at (when present and parseable) anchors the
        // membership, matching the explicit dates of the export contract.
        $bundleUuid = trim((string) ($data['membership_bundle_uuid'] ?? ''));
        if ($bundleUuid !== '') {
            $bundleStartOverride = null;
            $rawStart = trim((string) ($data['starts_at'] ?? ''));
            if ($rawStart !== '') {
                try {
                    $bundleStartOverride = Utilities::get_mdp_day_start($rawStart)->format('c');
                } catch (\Throwable $e) {
                    return RowResult::failed(sprintf('Invalid starts_at: %s', $e->getMessage()));
                }
            }

            $bundleResult = MembershipRowSupport::createBundleMember(
                (int) $user->ID,
                (int) $tierPostId,
                $bundleUuid,
                $person,
                $data,
                $stagingId,
                $this->logger,
                'individual',
                $bundleStartOverride
            );

            if ($bundleResult->isSkipped()) {
                return RowResult::skipped((string) $bundleResult->message);
            }
            if (!$bundleResult->isCreated()) {
                return RowResult::failed((string) $bundleResult->message);
            }

            $membershipId = (int) $bundleResult->membershipId;
            $this->recordMembershipPost($stagingId, $membershipId);

            return RowResult::imported(null, sprintf(
                'Individual Membership created through bundle: Membership post#%d, Wicket UUID#%s',
                $membershipId,
                (string) ($bundleResult->wicketUuid ?: $wicketUuid)
            ));
        }

        try {
            $startsAt = Utilities::get_mdp_day_start($this->requiredDate($data, 'starts_at'));
            $endsAt = Utilities::get_mdp_day_end($this->requiredDate($data, 'ends_at'));
            $expiresRaw = trim((string) ($data['expires_at'] ?? ''));
            if ($expiresRaw === '') {
                $expiresYmd = (clone $endsAt)->setTimezone(Utilities::get_mdp_timezone())
                    ->modify(sprintf('%+d days', (int) $tierShape['grace_period_days']))
                    ->format('Y-m-d');
                $expiresAt = Utilities::get_mdp_day_end($expiresYmd);
            } else {
                $expiresAt = Utilities::get_mdp_day_end($expiresRaw);
            }
            $earlyRenewYmd = (clone $endsAt)->setTimezone(Utilities::get_mdp_timezone())
                ->modify(sprintf('%+d days', -1 * (int) $tierShape['early_renew_days']))
                ->format('Y-m-d');
            $earlyRenewAt = Utilities::get_mdp_day_start($earlyRenewYmd);
        } catch (\Throwable $e) {
            return RowResult::failed(sprintf('Invalid date: %s', $e->getMessage()));
        }

        $startsIso = $startsAt->format('c');
        $endsIso = $endsAt->format('c');
        $expiresIso = $expiresAt->format('c');
        $earlyRenewIso = $earlyRenewAt->format('c');
        $status = MembershipRowSupport::deriveStatus($startsIso, $endsIso, $expiresIso);
        if ($status === null) {
            return RowResult::failed('Could not derive a membership status from the row dates.');
        }

        $displayName = $user->display_name === $personUuid
            ? trim($user->first_name . ' ' . $user->last_name)
            : $user->display_name;

        $tierName = trim((string) ($data['membership_tier'] ?? ''));
        if ($tierName === '') {
            $tierName = (string) ($tier->get_mdp_tier_name() ?: $tierUuid);
        }

        $mapping = [
            'membership_type'                         => $membershipType,
            'user_id'                                 => (int) $user->ID,
            'membership_user_uuid'                    => $personUuid,
            'membership_wp_user_display_name'         => $displayName,
            'user_name'                               => $displayName,
            'membership_wp_user_last_name'            => $user->last_name,
            'membership_wp_user_email'                => $user->user_email,
            'user_email'                              => $user->user_email,
            'membership_status'                       => $status,
            'membership_starts_at'                    => $startsIso,
            'membership_ends_at'                      => $endsIso,
            'membership_expires_at'                   => $expiresIso,
            'membership_early_renew_at'               => $earlyRenewIso,
            'membership_seats'                        => 1,
            'membership_tier_post_id'                 => (int) $tierPostId,
            'membership_tier_uuid'                    => $tierShape['tier_uuid'] ?: $tierUuid,
            'membership_tier_name'                    => $tierName,
            'membership_next_tier_id'                 => (int) $tierShape['next_tier'],
            'membership_next_tier_form_page_id'       => (int) $tierShape['next_tier_form_page_id'],
            'membership_next_tier_subscription_renewal' => (bool) $tierShape['next_tier_subscription_renewal'],
            'membership_wicket_uuid'                  => $wicketUuid,
            'membership_parent_order_id'              => '',
            'membership_product_id'                   => '',
            'membership_subscription_id'              => '',
            'membership_period'                       => $tierShape['period_type'],
            'membership_interval'                     => $tierShape['period_count'],
        ];

        $previousExternalId = trim((string) ($data['previous_external_id'] ?? ''));
        if ($previousExternalId !== '') {
            $mapping['previous_membership_post_id'] = $previousExternalId;
        }

        try {
            $controller = new Membership_Controller();
            $membershipId = $controller->create_local_membership_record(
                $mapping,
                $wicketUuid,
                MembershipRowSupport::toBool($data['skip_approval'] ?? false)
            );
        } catch (\Throwable $e) {
            return RowResult::failed(sprintf('Individual membership creation threw: %s', $e->getMessage()));
        }

        if (is_wp_error($membershipId) || empty($membershipId)) {
            $reason = is_wp_error($membershipId) ? $membershipId->get_error_message() : 'empty post ID';

            return RowResult::failed(sprintf('Local individual membership creation failed (%s).', $reason));
        }
        $membershipId = (int) $membershipId;
        $this->recordMembershipPost($stagingId, $membershipId);

        if ($status === Wicket_Memberships::STATUS_DELAYED && function_exists('as_schedule_single_action')) {
            as_schedule_single_action(
                (int) strtotime($startsIso),
                'expire_old_membership_on_new_starts_at',
                ['previous_membership_post_id' => 0, 'new_membership_post_id' => $membershipId],
                'wicket-membership-plugin',
                false
            );
        }

        if ($previousExternalId !== '') {
            $mapping['membership_post_id'] = $membershipId;
            try {
                (new Membership_Controller())->scheduler_dates_for_expiry($mapping);
            } catch (\Throwable $e) {
                $this->logger?->warning('Delta membership date scheduling threw.', [
                    'membership_post_id' => $membershipId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (MembershipRowSupport::shouldCreateRenewalSubscription($status, (bool) $tierShape['next_tier_subscription_renewal'])) {
            $this->fireSafe('wicket_import_create_subscription', [
                $membershipId,
                (int) $user->ID,
                $data,
                $stagingId,
                'renewal_placeholder',
            ]);
        }

        // Flow-scoped post-create hook: the member hook is reserved for the
        // member flow so member-only client listeners never run for export rows.
        $this->fireSafe('wicket_import_post_individual_membership_create', [
            $membershipId,
            $person,
            $data,
            $stagingId,
        ]);

        return RowResult::imported(null, sprintf(
            'Individual Membership created: post#%d, Wicket UUID#%s',
            $membershipId,
            $wicketUuid
        ));
    }

    private function recordMembershipPost(int $stagingId, int $membershipId): void
    {
        $staging = Plugin::get_instance()->StagingTable();
        $staging->updateExtensionMetadata(
            $stagingId,
            array_merge($staging->getExtensionMetadata($stagingId), ['membership_post_id' => $membershipId])
        );
    }

    /**
     * @param array<string,mixed> $data
     */
    private function requiredDate(array $data, string $key): string
    {
        $value = trim((string) ($data[$key] ?? ''));
        if ($value === '') {
            throw new \RuntimeException(sprintf('Missing %s.', $key));
        }

        return $value;
    }

    /**
     * @return array<string,mixed>
     */
    private function decode(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return is_array($raw) ? $raw : [];
    }

    /**
     * @param list<mixed> $args
     */
    private function fireSafe(string $hook, array $args): void
    {
        try {
            do_action($hook, ...$args);
        } catch (\Throwable $e) {
            $this->logger?->warning(sprintf('%s handler threw after membership creation; the row stays created.', $hook), [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
