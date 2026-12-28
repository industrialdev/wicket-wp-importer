<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Flows;

use Wicket_Memberships\Membership_Bundle;
use Wicket_Memberships\Membership_Bundle_Config;
use Wicket_Memberships\Subscription_Manager;
use Wicket_Memberships\Utilities;
use Wicket_Memberships\Wicket_Memberships;
use WicketImporter\BulkImport\Subscriptions\RowProcessor;
use WicketImporter\BulkImport\Subscriptions\RowResult;
use WicketImporter\Services\Logger;
use WicketImporter\WicketImporter as Plugin;

/**
 * The membership-bundle flow RowProcessor (flow 'bundle').
 *
 * One staged row = one Membership Bundle container post, created from an
 * existing MDP bundle UUID (the CSV is an MDP export). Bundle members are NOT
 * imported here — they arrive through the member flow with a bundle UUID, so
 * packages must run the bundle step before the member step.
 *
 * Mirrors wicket-wp-memberships' Bundle_Import_Controller::create_bundle(),
 * but runs through the importer's staging/validation/result machinery and
 * Action Scheduler chunking. The MDP UUID meta is written LAST so a row that
 * fails before that point retries as a fresh post instead of being skipped as
 * already-imported.
 */
final class BundleRowProcessor implements RowProcessor
{
    public function __construct(private readonly ?Logger $logger = null) {}

    public function process(array $row): RowResult
    {
        $data = $this->decode($row['raw_data'] ?? null);
        $stagingId = (int) ($row['id'] ?? 0);

        $mdpUuid = trim((string) ($data['membership_bundle_uuid'] ?? ''));
        if ($mdpUuid === '') {
            return RowResult::failed('Missing Membership Bundle UUID.');
        }

        if ($this->bundleExists($mdpUuid)) {
            return RowResult::skipped(sprintf('Already exists: Membership Bundle UUID#%s', $mdpUuid));
        }

        $configPostId = (int) trim((string) ($data['bundle_config_id'] ?? ''));
        if ($configPostId <= 0) {
            return RowResult::failed(sprintf('Missing or invalid Bundle_Config_ID for Membership Bundle UUID#%s.', $mdpUuid));
        }
        $config = new Membership_Bundle_Config($configPostId);
        if ($config->get_post_id() <= 0) {
            return RowResult::failed(sprintf(
                'Bundle_Config_ID#%d does not resolve to a valid Membership Bundle Config for Membership Bundle UUID#%s.',
                $configPostId,
                $mdpUuid
            ));
        }

        $name = trim((string) ($data['name'] ?? ''));
        $orgUuid = trim((string) ($data['organization_uuid'] ?? ''));
        $ownerUuid = trim((string) ($data['owner_uuid'] ?? ''));
        if ($name === '' || $orgUuid === '' || $ownerUuid === '') {
            return RowResult::failed('Missing Name, Organization_UUID or Owner_UUID.');
        }

        try {
            $startsIso = Utilities::get_mdp_day_start($this->requiredDate($data, 'starts_at'))->format('c');
            $endsAt = Utilities::get_mdp_day_end($this->requiredDate($data, 'ends_at'));
            $endsIso = $endsAt->format('c');

            $expiresRaw = trim((string) ($data['expires_at'] ?? ''));
            if ($expiresRaw !== '') {
                $expiresIso = Utilities::get_mdp_day_end($expiresRaw)->format('c');
            } else {
                // Same fallback the old controller uses: ends_at + the bundle
                // config's late-fee window, counted on the end's MDP day.
                $graceDays = (int) $config->get_late_fee_window_days();
                $expiresYmd = (clone $endsAt)->setTimezone(Utilities::get_mdp_timezone())
                    ->modify(sprintf('%+d days', $graceDays))
                    ->format('Y-m-d');
                $expiresIso = Utilities::get_mdp_day_end($expiresYmd)->format('c');
            }
        } catch (\Throwable $e) {
            return RowResult::failed(sprintf('Invalid date: %s', $e->getMessage()));
        }

        try {
            // sync_to_mdp: false — this bundle already exists in the MDP (it is
            // being imported from there); creating it again would duplicate it.
            $bundle = Membership_Bundle::create($name, $configPostId, $orgUuid, $ownerUuid, $startsIso, false);
        } catch (\Throwable $e) {
            return RowResult::failed(sprintf(
                'Membership_Bundle::create failed for Membership Bundle UUID#%s: %s',
                $mdpUuid,
                $e->getMessage()
            ));
        }

        if (empty($bundle)) {
            return RowResult::failed(sprintf('Membership_Bundle::create returned null for Membership Bundle UUID#%s.', $mdpUuid));
        }

        $datesOk = $bundle->set_dates([
            'starts_at'  => $startsIso,
            'ends_at'    => $endsIso,
            'expires_at' => $expiresIso,
        ]);

        $status = $this->deriveStatus($startsIso, $endsIso, $expiresIso);
        if ($status === null) {
            return RowResult::failed(sprintf(
                'Could not derive a bundle status from the dates for Membership Bundle UUID#%s.',
                $mdpUuid
            ));
        }

        if (!$datesOk || !$bundle->set_membership_status($status)) {
            return RowResult::failed(sprintf(
                'Failed to apply CSV dates/status to bundle post#%d (Membership Bundle UUID#%s).',
                $bundle->post_id,
                $mdpUuid
            ));
        }

        // Best-effort: the bundle post is created and dated; a WCS resync throw
        // must not fail the row before the MDP UUID is stamped (that would leave
        // a post that a re-run duplicates). The row message carries a note so
        // the operator sees the subscription dates may need a manual fix.
        $resyncNote = '';
        try {
            $this->resyncBundleSubscription($bundle, $startsIso, $endsIso, $expiresIso, $status);
        } catch (\Throwable $e) {
            $resyncNote = ' (subscription resync threw; check its dates)';
            $this->logger?->warning('Bundle subscription resync threw; bundle created, subscription dates may need a manual fix.', [
                'bundle_post_id' => $bundle->post_id,
                'error' => $e->getMessage(),
            ]);
        }

        // Match the member flow: fall back to the WP post ID when the CSV does
        // not supply an External_ID, so the MDP always gets a value.
        $externalId = trim((string) ($data['external_id'] ?? ''));
        if ($externalId === '') {
            $externalId = (string) $bundle->post_id;
        }
        $externalIdNote = '';
        update_post_meta($bundle->post_id, 'membership_bundle_external_id', $externalId);

        // Best-effort MDP external-id sync: a missing/invalid bundle UUID on
        // the MDP side must not fail the row (the local meta is the source of
        // truth already written).
        if (function_exists('wicket_update_bundle_membership_external_id')) {
            try {
                $sync = wicket_update_bundle_membership_external_id($mdpUuid, $externalId);
                if (is_wp_error($sync)) {
                    $externalIdNote = ' (MDP external_id sync failed, saved locally only)';
                }
            } catch (\Throwable $e) {
                $externalIdNote = ' (MDP external_id sync threw, saved locally only)';
            }
        }

        // Seed the MDP UUID last, only after every prior step succeeded: this
        // is what makes the row skip-safe on a re-run.
        update_post_meta($bundle->post_id, 'membership_bundle_mdp_uuid', $mdpUuid);

        $staging = Plugin::get_instance()->StagingTable();
        $staging->updateExtensionMetadata(
            $stagingId,
            array_merge($staging->getExtensionMetadata($stagingId), ['bundle_post_id' => (int) $bundle->post_id])
        );

        $this->fireSafe('wicket_import_post_bundle_create', [
            (int) $bundle->post_id,
            $data,
            $stagingId,
        ]);

        return RowResult::imported(null, sprintf(
            'Membership Bundle created: post#%d, Membership Bundle UUID#%s%s%s',
            $bundle->post_id,
            $mdpUuid,
            $externalIdNote,
            $resyncNote
        ));
    }

    /**
     * Align the bundle's WC subscription dates and status to the CSV values.
     * Membership_Bundle::create() derives them from the config and starts the
     * subscription pending, so both diverge from the CSV once set_dates() /
     * set_membership_status() override the bundle post. Mirrors the old
     * Bundle_Import_Controller::resync_bundle_subscription().
     */
    private function resyncBundleSubscription(
        Membership_Bundle $bundle,
        string $startsIso,
        string $endsIso,
        string $expiresIso,
        string $status
    ): void {
        if (!function_exists('wcs_get_subscription')) {
            return;
        }

        $subscriptionId = $bundle->get_subscription_id();
        if (!$subscriptionId) {
            return;
        }
        $subscription = wcs_get_subscription($subscriptionId);
        if (!$subscription) {
            return;
        }

        $dates = [
            'next_payment' => date('Y-m-d H:i:s', strtotime($endsIso)),
            'end'          => date('Y-m-d H:i:s', strtotime($expiresIso)),
        ];
        $subscription->update_dates(Subscription_Manager::prepare_dates($dates, $subscription));

        // deriveStatus() only yields active/delayed/expired. active/expired map
        // directly to WCS statuses; delayed bundles keep the subscription
        // pending — no billing should fire before the bundle's start date.
        $statusMap = [
            Wicket_Memberships::STATUS_ACTIVE  => 'active',
            Wicket_Memberships::STATUS_EXPIRED => 'expired',
        ];
        if (isset($statusMap[$status])) {
            $subscription->update_status($statusMap[$status]);
        }

        $subscription->save();
    }

    /**
     * Derive bundle status from the date window: active inside [starts_at,
     * ends_at) or inside the grace window [ends_at, expires_at); delayed when
     * the start is in the future; expired after the end. Mirrors the old
     * controller's derive_status().
     */
    private function deriveStatus(string $startsAt, string $endsAt, string $expiresAt): ?string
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
     * True when a local bundle post already carries this MDP UUID.
     */
    private function bundleExists(string $mdpUuid): bool
    {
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

        return $query->have_posts();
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
            $this->logger?->warning(sprintf('%s handler threw after bundle creation; the row stays created.', $hook), [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
