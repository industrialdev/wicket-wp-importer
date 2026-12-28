<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport;

use Wicket_Memberships\Membership_Bundle;
use Wicket_Memberships\Membership_Bundle_Config;
use Wicket_Memberships\Membership_Controller;
use Wicket_Memberships\Membership_Tier;
use Wicket_Memberships\Utilities;
use WicketImporter\WicketImporter as Plugin;

/**
 * Creates the wicket_membership CPT for one import row by delegating to the
 * canonical wicket-wp-memberships pipeline.
 *
 * Design (see atlas/packages/wicket-wp-importer/architecture.md AD1, AD10, AD15; atlas/packages/wicket-wp-importer/import-pipeline.md):
 *  - Core stays generic. This adapter owns NO client domain logic; per-tenant
 *    behaviour arrives through the wicket_import_* filters/actions it fires.
 *  - Per AD10 the adapter never calls the WC Subscriptions API. It fires
 *    wicket_import_create_subscription and an extension (OBA / cheque) does it.
 *  - Per AD15 (MDP priority ladder) the adapter delegates to the rung-1
 *    memberships wrappers rather than reinventing their logic:
 *      * dates    -> Membership_Config::get_membership_dates() (anniversary /
 *                    seasonal / align-end-dates / grace / early-renew in one call)
 *      * MDP      -> Membership_Controller::create_mdp_record() (dedup +
 *                    previous-membership + base-plugin version-compat)
 *      * CPT      -> Membership_Controller::create_local_membership_record()
 *      * WP user  -> wicket_create_wp_user_if_not_exist() (rung-2 base helper)
 *    No direct MDP API call exists in this class.
 *
 * Flow: pre-membership gate -> resolve WP user -> resolve start via filter
 *       -> compute dates from tier config -> build mapping -> assign MDP
 *       membership (with dedup) -> CPT -> fire subscription action -> fire
 *       post-create action.
 */
final class ImportAdapter
{
    /**
     * Create one membership CPT (and its MDP membership) for a staged row.
     *
     * @param MemberData $data Resolved person + row + tier + staging id.
     *
     * @return MembershipResult created | skipped | failed.
     */
    public function create(MemberData $data): MembershipResult
    {
        // Task 12.5 / 14.1: extension may veto this row before any work is done.
        // Contract: filter returns true (proceed), a non-empty string (skip with
        // reason), or WP_Error (skip with error message). A false return is treated
        // as a skip with a generic reason for backwards-compat. Returning a reason
        // directly is the supported path — reading it back from the readonly row
        // does not work (B4). Subscription creation is coupled to this gate: a veto
        // suppresses wicket_import_create_subscription as well.
        $veto = apply_filters('wicket_import_pre_membership_create', true, $data->row, $data->person);
        if ($veto === true) {
            // proceed
        } elseif (is_wp_error($veto)) {
            return MembershipResult::skipped($veto->get_error_message());
        } elseif ($veto === false) {
            return MembershipResult::skipped('Skipped by extension (wicket_import_pre_membership_create).');
        } else {
            return MembershipResult::skipped((string) $veto);
        }

        $tier = new Membership_Tier($data->tierPostId);
        if (empty($tier->tier_data)) {
            return MembershipResult::failed(sprintf('Tier post %d could not be loaded.', $data->tierPostId));
        }

        // WP user resolved from the MDP person UUID, mirroring the memberships
        // Import_Controller. Names/email are passed through to avoid a second fetch.
        $user_id = $this->resolveUserId($data);
        if (!$user_id) {
            return MembershipResult::failed(sprintf('Could not resolve WP user for person %s.', $data->personUuid));
        }

        // Bundle-member path: a row carrying a Membership_Bundle_UUID creates
        // the membership THROUGH its bundle (bundle dates/status, bundle
        // subscription line item), never as a standalone record. Mirrors
        // Import_Controller::create_bundle_member(). Requires the bundle flow
        // to have run first (the bundle post must exist).
        if (trim((string) ($data->row['membership_bundle_uuid'] ?? '')) !== '') {
            return $this->createBundleMember($data, $tier, (int) $user_id);
        }

        // Resolve the start ONCE and feed the same value to both the MDP assign
        // call and the CPT mapping (fixes S2: three independent "now"s).
        // 14.2: extension may override. Default null -> today, start of MDP day.
        $start_date = apply_filters('wicket_import_membership_start_date', null, $data->row);
        $starts_iso = $this->resolveStartDate($start_date);

        // Dates (start/end/expires/early-renew) come from the tier's config via the
        // source-of-truth calculator (fixes B1: anniversary/seasonal/align cycles,
        // and B2: ends_at no longer collapses to start when a config resolves).
        $dates = $this->resolveDates($tier, $starts_iso);

        // 14.3: membership status. Advisory only — create_local_membership_record
        // overrides to PENDING for approval-required tiers and DELAYED when start
        // is in the future. The filter is the default for the common case. (S3.)
        $status = apply_filters('wicket_import_membership_status', 'active', $data->row);

        // Build the full $membership shape used by BOTH the MDP creator (needs
        // person_uuid + tier_uuid + starts/ends + grace for dedup) and the CPT
        // creator (needs the full meta shape).
        $mapping = $this->buildMapping($data, $user_id, $tier, $status, $dates, $starts_iso);

        // Assign the MDP membership via the rung-1 wrapper (fixes B3: dedup via
        // check_mdp_membership_record_exists; D3: previous-membership + version-
        // compat). Returns '' on error and sets the controller's error_message.
        $controller = new Membership_Controller();
        $wicket_uuid_raw = $controller->create_mdp_record($mapping);

        if (empty($wicket_uuid_raw)) {
            // create_mdp_record() returns '' on any MDP assign failure (its
            // internal dedup means a retry returns an existing UUID). Since the
            // memberships fix branch it exposes the real MDP error via
            // get_error_message() and also wc_log_mship_error()s it; include it
            // here so the row shows the actual cause (e.g. a 422 for an inverted
            // date window) rather than a generic method-level guess. The
            // method_exists guard keeps older builds (no accessor) on the legacy
            // message instead of fatalling.
            $mdp_error = method_exists($controller, 'get_error_message')
                ? trim((string) $controller->get_error_message())
                : '';
            $reason = $mdp_error !== ''
                ? sprintf('Membership_Controller::create_mdp_record failed: %s', $mdp_error)
                : 'Membership_Controller::create_mdp_record returned no UUID (MDP assign or dedup-query failure).';

            return MembershipResult::failed($reason);
        }
        $wicket_uuid = (string) $wicket_uuid_raw;
        $mapping['membership_wicket_uuid'] = $wicket_uuid;

        // Source-of-truth CPT creator. Returns the new/updated membership post ID.
        $membership_id = $controller->create_local_membership_record($mapping, $wicket_uuid);
        if (is_wp_error($membership_id) || empty($membership_id)) {
            // N1: guard against WP_Error (empty() alone would coerce an error to 1).
            // B10/D1: ACTUALLY persist the MDP UUID into extension_metadata so a
            // pipeline retry reuses it (create_mdp_record's dedup then returns the
            // same UUID rather than creating a second MDP membership). The comment
            // previously claimed this write but it was never performed.
            $staging = Plugin::get_instance()->StagingTable();
            $staging->updateExtensionMetadata(
                $data->stagingId,
                array_merge($staging->getExtensionMetadata($data->stagingId), ['membership_wicket_uuid' => $wicket_uuid])
            );

            return MembershipResult::failed(
                sprintf('CPT creation failed (MDP membership %s already assigned; retry-safe).', $wicket_uuid)
            );
        }

        // AD10: fire, don't call WCS. OBA subscribes (no order); cheque does NOT use this path.
        // Both post-create actions are fired safe: the membership is already created,
        // so an extension throw (e.g. OBA's Bar ID minter) must NOT demote this row to
        // needs_review — it is logged and the row stays 'created'. The subscription
        // action receives the staging row ID so the default InlineSubscriptionCreator
        // can write the created subscription ID back onto the staged row (WWID-2350).
        $this->fireSafe('wicket_import_create_subscription', [(int) $membership_id, $user_id, $data->row, (int) $data->stagingId]);

        // 14.4: post-create hook. stagingId is forwarded so extensions can write
        // extension_metadata (Bar ID, resolved tier name, View-in-MDP URL).
        $this->fireSafe('wicket_import_post_membership_create', [(int) $membership_id, $data->person, $data->row, $data->stagingId]);

        return MembershipResult::created((int) $membership_id, $wicket_uuid);
    }

    /**
     * Create a member membership THROUGH its bundle (row carries
     * membership_bundle_uuid). Mirrors Import_Controller::create_bundle_member:
     * bundle lookup by MDP UUID, tier-eligibility gate, first-product pick
     * (variation preferred), then Membership_Bundle::add_member with the
     * import-only status-guard bypass (historical bundles import as expired).
     */
    private function createBundleMember(MemberData $data, Membership_Tier $tier, int $userId): MembershipResult
    {
        $bundleUuid = trim((string) ($data->row['membership_bundle_uuid'] ?? ''));
        $bundlePostId = $this->findBundlePostId($bundleUuid);
        if ($bundlePostId === 0) {
            return MembershipResult::failed(sprintf(
                'Membership Bundle not found for Membership_Bundle_UUID#%s. Import bundles before members.',
                $bundleUuid
            ));
        }

        $bundle = new Membership_Bundle($bundlePostId);

        if (!Membership_Bundle_Config::is_tier_eligible_for_bundle($bundle, $data->tierPostId)) {
            return MembershipResult::skipped(sprintf(
                'Skipped: membership tier is not eligible for this bundle configuration. Membership_Bundle_UUID#%s',
                $bundleUuid
            ));
        }

        $products = $tier->get_products_data();
        if (empty($products)) {
            return MembershipResult::failed('Membership tier has no products configured.');
        }
        // Pass parent product_id and variation_id separately: Membership_Bundle's
        // provisioner validates product_id against the tier's PARENT ids and
        // stores variation_id ?? product_id as membership_product_id. Passing a
        // variation id as product_id (what the old org/individual CSV import
        // did) fails with product_tier_mismatch for every variable-product tier.
        $entry = $products[0];
        $productId = (int) ($entry['product_id'] ?? 0);
        $variationId = !empty($entry['variation_id']) ? (int) $entry['variation_id'] : null;
        if ($productId <= 0 && $variationId !== null) {
            $productId = $variationId;
        }

        // Historical bundles: add_member()'s start-date resolver refuses a bundle
        // that has already ended (bundle_ended). Anchor the member to the bundle's
        // own start date in that case so a migrated historical bundle accepts its
        // members; live/future bundles keep the normal dynamic resolution.
        $startOverride = null;
        $dates = $bundle->get_dates();
        if (is_array($dates) && !empty($dates['starts_at']) && !empty($dates['ends_at'])) {
            $now = new \DateTime('now', new \DateTimeZone('UTC'));
            $bundleEnd = new \DateTime((string) $dates['ends_at'], new \DateTimeZone('UTC'));
            if ($now > $bundleEnd) {
                $startOverride = (string) $dates['starts_at'];
            }
        }

        $result = $bundle->add_member(
            user_id: $userId,
            tier_post_id: $data->tierPostId,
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
        $this->fireSafe('wicket_import_post_membership_create', [$membershipId, $data->person, $data->row, $data->stagingId]);

        return MembershipResult::created($membershipId, $wicketUuid);
    }

    /**
     * Resolve a bundle post ID by its MDP UUID meta (0 when not imported yet).
     */
    private function findBundlePostId(string $mdpUuid): int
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

    /**
     * Resolve (creating if absent) the WP user for an MDP person UUID.
     * Mirrors wicket-wp-memberships/includes/Import_Controller.php which calls
     * wicket_create_wp_user_if_not_exist() with the person UUID as login.
     */
    private function resolveUserId(MemberData $data): int|false
    {
        $user = get_user_by('login', $data->personUuid);
        if ($user) {
            return (int) $user->ID;
        }

        // Pass the names we already have from the MDP person payload so the helper
        // doesn't re-fetch the person.
        $id = wicket_create_wp_user_if_not_exist(
            $data->personUuid,
            $data->person['first_name'] ?? null,
            $data->person['last_name'] ?? null,
            $data->person['email'] ?? null
        );

        return $id === false ? false : (int) $id;
    }

    /**
     * Fire a post-membership-create action whose handlers must not be able to
     * demote an already-successful row. An extension that throws (e.g. OBA's Bar
     * ID minter on an unexpected error) is logged and the row stays 'created' —
     * the membership already exists, so 'needs_review' would misreport it.
     *
     * @param string        $hook  Action name.
     * @param list<mixed>   $args  Positional args forwarded to do_action().
     */
    private function fireSafe(string $hook, array $args): void
    {
        try {
            do_action($hook, ...$args);
        } catch (\Throwable $e) {
            Plugin::get_instance()->Logger()->warning(
                sprintf('%s handler threw after membership creation; the row stays "created".', $hook),
                ['error' => $e->getMessage()]
            );
        }
    }

    /**
     * Normalize any filter-returned start date to a single ISO-8601 string in the
     * MDP timezone (start of day). Computed once so MDP and CPT share the value.
     */
    private function resolveStartDate(mixed $start_date): string
    {
        if ($start_date instanceof \DateTimeInterface) {
            return Utilities::get_mdp_day_start($start_date->format('Y-m-d'))->format('c');
        }
        if (is_string($start_date) && $start_date !== '') {
            return Utilities::get_mdp_day_start($start_date)->format('c');
        }

        // Default: today, start of MDP day. Same value flows to MDP + CPT.
        return Utilities::get_mdp_day_start('now')->format('c');
    }

    /**
     * Compute the full date set from the tier's config, anchored to the
     * importer's resolved start. Prefers Membership_Config::
     * get_membership_dates_for_start() (admit-anchored); falls back to the legacy
     * get_membership_dates() on older memberships builds. Falls back to a +1-year
     * window only when the tier has no config (mirrors MDP's own default).
     *
     * @return array{start_date:string,end_date:string,expires_at:string,early_renew_at:string}
     */
    private function resolveDates(Membership_Tier $tier, string $starts_iso): array
    {
        $config = $tier->get_config();
        if ($config) {
            // Anchor the full date set to the importer's resolved start (the admit
            // date), not to today. Membership_Config::get_membership_dates() builds
            // a new membership off 'now' and ignores any passed start, so end /
            // expires_at / early_renew_at would all hang off the import run date.
            // get_membership_dates_for_start() takes the start as a direct argument
            // and reuses the same anniversary / seasonal / grace / early-renew
            // engine. Guarded so this stays safe until the memberships build
            // shipping that method is deployed; the legacy path is the fallback.
            if (method_exists($config, 'get_membership_dates_for_start')) {
                $dates = $config->get_membership_dates_for_start($starts_iso);
            } else {
                $dates = $config->get_membership_dates([]);
                // Legacy-fallback safety (WWID-2199): get_membership_dates([])
                // anchors every date on today for a new membership and ignores
                // our admit-derived start. On a seasonal config with a fixed
                // period end (e.g. Dec 31) that produces end_date <= start
                // whenever the admit date lands in a future season, and the MDP
                // then 422-rejects the assign (ends_at must be after starts_at).
                // get_membership_dates_for_start() is the real fix; this roll is
                // the version-agnostic backstop so an older memberships build can
                // never emit an inverted window. end-derived expires_at advances
                // in lockstep; early_renew_at is start-derived and stays put.
                $dates['end_date'] = $this->rollSeasonalEndPastStart($dates['end_date'] ?? '', $starts_iso);
                $dates['expires_at'] = $this->rollSeasonalEndPastStart($dates['expires_at'] ?? '', $starts_iso);
            }

            // Both paths return start_date/end_date; expires_at and early_renew_at
            // are only set when configured. Backfill for the mapping. start_date is
            // $starts_iso (authoritative; buildMapping uses it directly for
            // membership_starts_at). The method's own start_date is the same value.
            return [
                'start_date'    => $starts_iso,
                'end_date'      => $dates['end_date'] ?? '',
                'expires_at'    => $dates['expires_at'] ?? $dates['end_date'] ?? '',
                'early_renew_at' => $dates['early_renew_at'] ?? $dates['end_date'] ?? '',
            ];
        }

        // No config: derive a simple +1-year window so the CPT ends_at never
        // collapses to the start (fixes B2 for the no-config path).
        $end_dt = new \DateTime($starts_iso, wp_timezone());
        $end_dt->modify('+1 year');
        $end_iso = Utilities::get_mdp_day_end($end_dt->format('Y-m-d'))->format('c');

        return [
            'start_date'    => $starts_iso,
            'end_date'      => $end_iso,
            'expires_at'    => $end_iso,
            'early_renew_at' => $end_iso,
        ];
    }

    /**
     * Advance a seasonal end/expiry ISO forward by whole years until it is
     * strictly after the resolved start.
     *
     * Backstop for the legacy get_membership_dates([]) fallback (WWID-2199): on
     * a fixed-end seasonal config that method anchors end on today, so a future
     * admit start produces end <= start and the MDP rejects the assign. Both
     * values share the same MDP-timezone offset, so a string compare is a valid
     * chronological ordering here. Capped so a misconfigured end can never loop.
     *
     * @param string $iso   End or expiry ISO (may be '').
     * @param string $floor Start ISO the value must strictly exceed.
     * @return string Rolled-forward ISO, or the original when already valid / empty.
     */
    private function rollSeasonalEndPastStart(string $iso, string $floor): string
    {
        if ($iso === '' || $iso > $floor) {
            return $iso;
        }

        $dt = \DateTime::createFromFormat(\DateTime::ATOM, $iso) ?: new \DateTime($iso);
        for ($i = 0; $i < 25 && $iso <= $floor; $i++) {
            $dt->modify('+1 year');
            $iso = $dt->format('c');
        }

        return $iso;
    }

    /**
     * Build the $membership array in the exact shape Membership_Controller::
     * create_local_membership_record() expects (the same shape used by the
     * memberships plugin's own Import_Controller). Also feeds create_mdp_record()
     * which requires person_uuid, membership_tier_uuid, membership_starts_at,
     * membership_ends_at, and membership_grace_period_days for its dedup query.
     *
     * @param array    $dates    Resolved dates from resolveDates().
     */
    private function buildMapping(
        MemberData $data,
        int $user_id,
        Membership_Tier $tier,
        string $status,
        array $dates,
        string $starts_iso
    ): array {
        $user = get_user_by('ID', $user_id);
        $name = $user ? trim($user->first_name . ' ' . $user->last_name) : ($data->person['email'] ?? '');

        // Grace window from the tier config; create_mdp_record forwards it to MDP.
        $config = $tier->get_config();
        $grace_days = $config ? (int) $config->get_late_fee_window_days() : 0;

        $ends = $dates['end_date'] !== '' ? $dates['end_date'] : $starts_iso;

        return [
            'membership_type'                         => 'individual',
            'person_uuid'                             => $data->personUuid,
            'user_id'                                 => $user_id,
            'membership_user_uuid'                    => $data->personUuid,
            'membership_wp_user_display_name'         => $name,
            'user_name'                               => $name,
            'membership_wp_user_last_name'            => $user ? $user->last_name : '',
            'membership_wp_user_email'                => $user ? $user->user_email : ($data->person['email'] ?? ''),
            'user_email'                              => $user ? $user->user_email : ($data->person['email'] ?? ''),
            'membership_status'                       => $status,
            'membership_starts_at'                    => $starts_iso,
            'membership_ends_at'                      => $ends,
            'membership_expires_at'                   => $dates['expires_at'] !== '' ? $dates['expires_at'] : $ends,
            'membership_early_renew_at'               => $dates['early_renew_at'] !== '' ? $dates['early_renew_at'] : $ends,
            'membership_grace_period_days'            => $grace_days,
            'membership_tier_post_id'                 => $data->tierPostId,
            'membership_tier_uuid'                    => $tier->get_mdp_tier_uuid(),
            'membership_tier_name'                    => $tier->get_mdp_tier_name(),
            'membership_next_tier_id'                 => $tier->get_next_tier_id() ?: 0,
            'membership_next_tier_form_page_id'       => $tier->get_next_tier_form_page_id() ?: 0,
            // S4: sourced from the tier, not hardcoded, so subscription-renewal tiers behave.
            'membership_next_tier_subscription_renewal' => $this->tierSubscriptionRenewal($tier),
            'membership_wicket_uuid'                  => '', // populated after create_mdp_record().
            'membership_parent_order_id'              => '',
            'membership_product_id'                   => '',
            'membership_subscription_id'              => '',
        ];
    }

    /**
     * Whether the tier renews via subscription (renewal_type === 'subscription').
     * Mirrors Import_Controller::get_tier_by_id() so we don't hardcode false (S4).
     */
    private function tierSubscriptionRenewal(Membership_Tier $tier): bool
    {
        $data = $tier->tier_data;

        return isset($data['renewal_type']) && $data['renewal_type'] === 'subscription';
    }
}
