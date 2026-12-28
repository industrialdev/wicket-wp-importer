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
 * The organization-membership flow RowProcessor (flow 'org').
 *
 * One staged row = one organization membership CPT built from an EXISTING MDP
 * organization membership UUID (the CSV is an MDP export; the MDP record is
 * the source of truth and the importer only creates the local record and
 * links it by external id). Mirrors the per-record logic of
 * wicket-wp-memberships' Import_Controller::create_organization_memberships(),
 * but runs through the importer's staging/validation/result machinery so it
 * gets conflict-free retry semantics, per-row isolation, the results CSV and
 * Action Scheduler chunking.
 *
 * Deliberate differences from the old controller:
 *  - The renewal subscription is created through the shared
 *    `wicket_import_create_subscription` hook with the `renewal_placeholder`
 *    context (AD10: the adapter does not call WCS; InlineSubscriptionCreator
 *    owns the canonical createSubscriptionForRenewal shape), fired only for
 *    active memberships under the plugin option rules.
 *  - A failed row never throws out of the processor: it returns RowResult so
 *    one bad row cannot halt a chunk.
 */
final class OrgRowProcessor implements RowProcessor
{
    public function __construct(private readonly ?Logger $logger = null) {}

    public function process(array $row): RowResult
    {
        $data = $this->decode($row['raw_data'] ?? null);
        $stagingId = (int) ($row['id'] ?? 0);

        $wicketUuid = trim((string) ($data['organization_membership_uuid'] ?? ''));
        if ($wicketUuid === '') {
            return RowResult::failed('Missing Organization_Membership_UUID.');
        }

        // Dedup by the MDP membership UUID, same as the old controller's
        // local_membership_exists(): a re-run skips rather than duplicating.
        if (MembershipRowSupport::localMembershipExists($wicketUuid)) {
            return RowResult::skipped(sprintf('Already exists: Wicket UUID#%s', $wicketUuid));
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

        $ownerUuid = trim((string) ($data['membership_owner_uuid'] ?? ''));
        if ($ownerUuid === '') {
            return RowResult::failed('Missing Membership_Owner_UUID.');
        }

        $user = get_user_by('login', $ownerUuid);
        if (!$user) {
            $userId = wicket_create_wp_user_if_not_exist($ownerUuid);
            $user = $userId ? get_user_by('id', (int) $userId) : false;
        }
        if (!$user) {
            return RowResult::failed(sprintf('Could not resolve WP user for owner %s.', $ownerUuid));
        }

        $orgUuid = trim((string) ($data['organization_uuid'] ?? ''));
        if ($orgUuid === '') {
            return RowResult::failed('Missing Organization_UUID.');
        }

        try {
            $startsAt = Utilities::get_mdp_day_start($this->requiredDate($data, 'starts_at'));
            $endsAt = Utilities::get_mdp_day_end($this->requiredDate($data, 'ends_at'));
            $expiresRaw = trim((string) ($data['expires_at'] ?? ''));
            if ($expiresRaw === '') {
                // Same fallback the old controller uses: ends_at + the tier
                // config's grace window, counted on the end's MDP day.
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

        $displayName = $user->display_name === $ownerUuid
            ? trim($user->first_name . ' ' . $user->last_name)
            : $user->display_name;

        $tierName = trim((string) ($data['membership_tier'] ?? ''));
        if ($tierName === '') {
            $tierName = (string) ($tier->get_mdp_tier_name() ?: $tierUuid);
        }

        $mapping = [
            'membership_type'                         => 'organization',
            'user_id'                                 => (int) $user->ID,
            'membership_user_uuid'                    => $ownerUuid,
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
            'organization_uuid'                       => $orgUuid,
            'membership_seats'                        => (int) ($data['max_assignments'] ?? 0),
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
            return RowResult::failed(sprintf('Organization membership creation threw: %s', $e->getMessage()));
        }

        if (is_wp_error($membershipId) || empty($membershipId)) {
            $reason = is_wp_error($membershipId) ? $membershipId->get_error_message() : 'empty post ID';

            return RowResult::failed(sprintf('Local organization membership creation failed (%s).', $reason));
        }
        $membershipId = (int) $membershipId;

        $staging = Plugin::get_instance()->StagingTable();
        $staging->updateExtensionMetadata(
            $stagingId,
            array_merge($staging->getExtensionMetadata($stagingId), ['membership_post_id' => $membershipId])
        );

        // Delayed memberships get the status-changeover action the old
        // controller scheduled, so a future start flips the prior record.
        if ($status === Wicket_Memberships::STATUS_DELAYED && function_exists('as_schedule_single_action')) {
            as_schedule_single_action(
                (int) strtotime($startsIso),
                'expire_old_membership_on_new_starts_at',
                ['previous_membership_post_id' => 0, 'new_membership_post_id' => $membershipId],
                'wicket-membership-plugin',
                false
            );
        }

        // Delta import (Previous_External_ID present): schedule the changeover
        // from the prior membership, same as the old controller.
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

        // AD10: fire, don't call WCS. The renewal_placeholder context tells the
        // core subscription creator to build the canonical placeholder shape.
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
        // member flow so member-only client listeners never run for org rows.
        $this->fireSafe('wicket_import_post_org_membership_create', [
            $membershipId,
            ['id' => $ownerUuid, 'email' => $user->user_email],
            $data,
            $stagingId,
        ]);

        return RowResult::imported(null, sprintf(
            'Organization membership created: post#%d, Wicket UUID#%s',
            $membershipId,
            $wicketUuid
        ));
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
     * Fire an action whose handler must not demote an already-created row.
     *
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
