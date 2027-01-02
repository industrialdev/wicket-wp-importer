<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Subscriptions;

use WicketImporter\BulkImport\Database\ImportStagingTable;
use WicketImporter\BulkImport\FlowRegistry;
use WicketImporter\BulkImport\Flows;
use WicketImporter\BulkImport\Package\PackageLock;
use WicketImporter\BulkImport\Package\PackageRepository;
use WicketImporter\Services\Logger;
use WicketImporter\Support\CsvStorage;
use WicketImporter\Support\Json;
use WP_Error;

/**
 * Generic bulk-import batch engine on Action Scheduler.
 *
 * Owns the per-batch lifecycle: start a run, then process it in bounded chunks
 * (WICKET_IMPORT_CHUNK_SIZE, filter wicket_import_chunk_size) via a
 * self-perpetuating AS action (hook wicket_import_process_chunk) until no
 * importable rows remain. Also writes the wicket_import_batches row so the
 * Import History tab renders real runs (G3).
 *
 * Phase 1 completion lands the batch in `pending_review` (the human gate
 * before Phase 2). The inline member path stays `completed` via
 * finishRunBySession; only the cheque/AS path arms the review gate.
 *
 * Single-chain model: one chunk action runs at a time per batch (each action
 * claims its own slice via ImportStagingTable::claimChunk, processes it, then
 * schedules the next). Concurrent AS runners are not assumed; if enabled
 * later, claimChunk must return claimed IDs rather than a count.
 *
 * The per-row WORK is the adapter's job: processRow() is a Slice-0 placeholder
 * that marks the row terminal. Slice 2 replaces it with the cheque pipeline
 * (resolver chain -> OrderCreator -> SubscriptionCreator) and the compensation
 * behavior on subscription failure (needs_review + retained order_id, no
 * auto-cancel).
 *
 * AS is a runtime dependency via WooCommerce Subscriptions (not vendored here),
 * so every as_* call is function_exists-guarded and a no-op outside a live
 * stack; the chain is then driven synchronously by tests.
 */
final class BatchProcessor
{
    /** The package that owns the chunk in progress, or '' when none does. */
    private string $chunkPackageId = '';

    /**
     * @var non-empty-string
     */
    private const TABLE = 'wicket_import_batches';

    /**
     * Action Scheduler hook a chunk action fires. Registered in
     * WicketImporter::plugin_setup(); the callback is processChunk().
     */
    public const CHUNK_HOOK = 'wicket_import_process_chunk';

    /**
     * Why a session's run may not start or continue (see fileStateBlock()).
     */
    public const FILE_NOT_READY = 'file_not_ready';
    public const FILE_STATE_UNREADABLE = 'file_state_unreadable';

    public function __construct(
        private readonly ?RowProcessor $rowProcessor = null,
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * Per-flow RowProcessors registered at plugin setup. A batch's
     * import_flow picks its processor; the constructor-injected one is the
     * default (the cheque flow, and the fallback when a flow has none).
     *
     * @var array<string,RowProcessor>
     */
    private array $flowProcessors = [];

    /**
     * Register the RowProcessor that owns one flow's per-row work.
     */
    public function registerRowProcessor(string $flow, RowProcessor $processor): void
    {
        $this->flowProcessors[$flow] = $processor;
    }

    /**
     * Extra chunks allowed beyond the expected chunk count before the
     * self-perpetuating chain is aborted (22.3). Guards against a runaway
     * loop where rows never reach a terminal status.
     */
    private const RESCHEDULE_HEADROOM = 5;

    /**
     * Seconds without staging-table activity before a running batch counts as
     * stalled (WWID-2439). Chunk cadence is per-second; five minutes of
     * silence means the Action Scheduler chain is dead (wp-cron miss), not
     * slow. Filter: wicket_import_stall_seconds, floored at 60.
     */
    public const STALL_SECONDS = 300;

    /**
     * Insert a `wicket_import_batches` row for the run start. Returns the new
     * batch_id (a UUID) so the caller can pass it to finishRun.
     */
    public function startRun(string $sessionId, string $csvFilename, int $createdByUserId, int $totalRows, string $flow = 'member'): string
    {
        global $wpdb;

        $batchId = \wp_generate_uuid4();

        // created_at auto-defaults to CURRENT_TIMESTAMP; the History tab's
        // "Started" column reads it, so no explicit run-start column is needed.
        // phase1_started_at records when the AS chain actually began (same
        // moment as the insert on this path). batch_label is the human-readable
        // reporting key (spec Story 12: YYYYMMDD-HHMM, site timezone) written to
        // _batch_id meta on every order + subscription; generated once here so
        // every chunk re-reads the SAME label from the row. import_flow tags
        // the session's column contract (member | cheque) for the run-route
        // flow guards.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}" . self::TABLE . ' (batch_id, session_id, status, csv_filename, created_by_user_id, csv_row_count, phase1_total, phase1_started_at, batch_label, import_flow) VALUES (%s, %s, %s, %s, %d, %d, %d, %s, %s, %s)',
            $batchId,
            $sessionId,
            'running',
            $csvFilename,
            $createdByUserId,
            $totalRows,
            $totalRows,
            \current_time('mysql', true),
            \current_time('Ymd-Hi'),
            in_array($flow, Flows::all(), true) ? $flow : Flows::MEMBER
        ));

        $this->logger?->info('Batch run started.', [
            'batch_id' => $batchId,
            'session_id' => $sessionId,
            'total_rows' => $totalRows,
        ]);

        return $batchId;
    }

    /**
     * Update the batch row with the run's final stats.
     *
     * @param array<string,int> $stats phase1_succeeded, phase1_failed, phase1_needs_review,
     *                          phase2_total, phase2_succeeded, phase2_failed, phase2_needs_review.
     *                          Unknown keys are ignored.
     */
    public function finishRun(string $batchId, string $status, array $stats, array $extraColumns = []): void
    {
        global $wpdb;

        $allowed = [
            'phase1_succeeded', 'phase1_failed', 'phase1_needs_review',
            'phase2_total', 'phase2_succeeded', 'phase2_failed', 'phase2_needs_review',
        ];
        $data = ['status' => $status, 'finished_at' => \current_time('mysql', true)];
        $formats = ['%s', '%s'];
        foreach ($allowed as $k) {
            if (array_key_exists($k, $stats)) {
                $data[$k] = (int) $stats[$k];
                $formats[] = '%d';
            }
        }
        foreach ($extraColumns as $column => $value) {
            $data[$column] = $value;
            $formats[] = is_int($value) ? '%d' : '%s';
        }

        $wpdb->update(
            $wpdb->prefix . self::TABLE,
            $data,
            ['batch_id' => $batchId],
            $formats,
            ['%s']
        );

        $this->logger?->info('Batch run finished.', array_merge(
            ['batch_id' => $batchId, 'status' => $status],
            array_intersect_key($stats, array_flip($allowed))
        ));

        $this->announceFinished($batchId, null, $status);
    }

    /**
     * Tell listeners that a batch ended, with the action wicket_import_batch_finished
     * (batch ID, session ID, status). The package driver listens, to release the package lock
     * and queue the next tick. A listener ignores a batch that no package step owns.
     */
    private function announceFinished(?string $batchId, ?string $sessionId, string $status): void
    {
        if (!has_action('wicket_import_batch_finished')) {
            return;
        }

        global $wpdb;
        if ($sessionId === null && $batchId !== null) {
            $sessionId = (string) $wpdb->get_var($wpdb->prepare(
                'SELECT session_id FROM ' . $wpdb->prefix . self::TABLE . ' WHERE batch_id = %s',
                $batchId
            ));
        }
        if ($batchId === null && $sessionId !== null) {
            $batchId = (string) $wpdb->get_var($wpdb->prepare(
                'SELECT batch_id FROM ' . $wpdb->prefix . self::TABLE . ' WHERE session_id = %s ORDER BY id DESC LIMIT 1',
                $sessionId
            ));
        }

        do_action('wicket_import_batch_finished', (string) $batchId, (string) $sessionId, $status);
    }

    /**
     * Finalize a run's batches row by session_id (used by the inline member
     * /run path, which has no batch_id in hand). Computes the phase-1 tally
     * from the session's import summary and updates the row's status + stats.
     */
    public function finishRunBySession(string $sessionId, string $status): void
    {
        $stats = $this->tally($sessionId, new ImportStagingTable());

        global $wpdb;
        $allowed = [
            'phase1_succeeded', 'phase1_failed', 'phase1_needs_review',
            'phase2_total', 'phase2_succeeded', 'phase2_failed', 'phase2_needs_review',
        ];
        $data = ['status' => $status, 'finished_at' => \current_time('mysql', true)];
        $formats = ['%s', '%s'];
        foreach ($allowed as $k) {
            if (array_key_exists($k, $stats)) {
                $data[$k] = (int) $stats[$k];
                $formats[] = '%d';
            }
        }

        $wpdb->update(
            $wpdb->prefix . self::TABLE,
            $data,
            ['session_id' => $sessionId],
            $formats,
            ['%s']
        );

        $this->announceFinished(null, $sessionId, $status);
    }

    /**
     * Clear a batch that has not started Phase 2 (WWID-2437).
     *
     * The single escape hatch for "I uploaded the wrong file": the History
     * admin-post handler and the REST DELETE route both funnel through here
     * so the status guard exists exactly once.
     *
     * Guard: sessions with no batch row yet (uploaded + validated, never
     * run — the validation screen's Restart Upload case), pending (staged,
     * not started), running (run in flight or stuck), pending_review (Phase
     * 1 done, human gate), failed batches whose Phase 2 never started
     * (a reschedule-cap abort lands there with rows still pending, which
     * block uploads forever — the stuck-batch case WWID-2437 exists for),
     * and abandoned batches whose Phase 2 never started (re-clear exists
     * only to cancel the orders Phase 1 left behind, WWID-2437 follow-up)
     * are clearable. Once Phase 2 starts the run moves money (On Hold ->
     * processing) and Action Scheduler chunks may be mid-flight, so those
     * states are refused.
     *
     * Audit policy: only a truly pre-run state ('pending', nothing ever
     * claimed) deletes its staged rows + source CSV. Everything else may
     * have written durable Woo work, so its rows and CSV are KEPT: the
     * batches row lands in `abandoned` and the staged rows stay as the
     * per-row record of what touched Woo. This includes a 'running' clear
     * (WWID-2437 follow-up: Action Scheduler chunks write order_id onto
     * rows while the batch is still 'running', so prerun-deleting a running
     * batch orphaned those orders On Hold forever, with no recovery path —
     * the abandoned batch's cleanup is that recovery). Still-pending rows
     * of kept batches are flipped to 'expired' in place: they were never
     * claimed, and pending rows are what hasActiveSession() counts, so
     * keeping them pending would keep blocking uploads. Retained rows never
     * block new uploads and the TTL cron expires 'pending' rows only, so
     * nothing rots.
     *
     * When $cleanupOrders is true (opt-in checkbox), every order this session
     * created that is still On Hold is cancelled together with its stored
     * subscriptions. The D3 dedup skips members carrying an On Hold order, so
     * a re-upload of the corrected file needs them out of the way first.
     * Orders that moved past On Hold are skipped, never touched. Cancelled,
     * not trashed: trash risks hard deletion by a site's privacy retention
     * cron, while a cancelled order stays auditable and still falls out of
     * the On Hold dedup query.
     *
     * @return array{status: string, rows_deleted: bool, orders_cancelled: int, subscriptions_cancelled: int, orders_skipped: int, orders_remaining: int}|WP_Error
     */
    public function clearSession(string $sessionId, bool $cleanupOrders = false)
    {
        $batch = $this->getBatchBySession($sessionId);
        $status = (string) ($batch['status'] ?? '');
        // No batch row = uploaded but never run: always pre-run, always clearable.
        // A failed batch is clearable only while Phase 2 never started (see
        // docblock); once payments moved it keeps its audit trail.
        $phase2Started = ($batch['phase2_started_at'] ?? null) !== null;
        if ($status !== ''
            && !in_array($status, ['pending', 'running', 'pending_review'], true)
            && !($status === 'failed' && !$phase2Started)
            && !($status === 'abandoned' && !$phase2Started)) {
            return new WP_Error(
                'batch_not_clearable',
                sprintf(
                    'Only pending, running, pending_review, failed-before-Phase-2, or abandoned-before-Phase-2 batches can be cleared; this batch is "%s".',
                    $status !== '' ? $status : 'unknown'
                )
            );
        }

        $fromStatus = $status !== '' ? $status : 'pending';
        // Only a truly pre-run state deletes rows: 'pending' never claimed a
        // row nor wrote Woo work. failed-without-Phase-2 shares the
        // pending_review audit branch (it may have written orders in Phase
        // 1), and so do 'running' (mid-run orders from settled chunks) and
        // 'abandoned' (re-clear keeps the audit record).
        $prerun = $fromStatus === 'pending';
        // An abandoned re-clear exists only to cancel what Phase 1 left
        // behind (its form carries no checkbox), so cleanup is forced, not
        // opt-in.
        if ($fromStatus === 'abandoned') {
            $cleanupOrders = true;
        }

        $ordersCancelled = 0;
        $subscriptionsCancelled = 0;
        $ordersSkipped = 0;
        if ($cleanupOrders && !$prerun) {
            [$ordersCancelled, $subscriptionsCancelled, $ordersSkipped] = $this->cancelCreatedOrders($sessionId);
        }

        // Finalize the batches row BEFORE deleting rows so the stored phase
        // stats tally from real data (same ordering as the old admin handler).
        $this->finishRunBySession($sessionId, $prerun ? 'cleared' : 'abandoned');

        $rowsDeleted = false;
        if ($prerun) {
            (new ImportStagingTable())->deleteSession($sessionId);
            CsvStorage::delete($sessionId);
            $rowsDeleted = true;
        } elseif (in_array($fromStatus, ['failed', 'running', 'abandoned'], true)) {
            (new ImportStagingTable())->expireSessionPendingRows($sessionId);
        }

        $this->logger?->info('Import batch cleared.', [
            'session_id'              => $sessionId,
            'from_status'             => $fromStatus,
            'cleanup_orders'          => $cleanupOrders,
            'orders_cancelled'        => $ordersCancelled,
            'subscriptions_cancelled' => $subscriptionsCancelled,
            'orders_skipped'          => $ordersSkipped,
        ]);

        return [
            'status'                  => $prerun ? 'cleared' : 'abandoned',
            'rows_deleted'            => $rowsDeleted,
            'orders_cancelled'        => $ordersCancelled,
            'subscriptions_cancelled' => $subscriptionsCancelled,
            'orders_skipped'          => $ordersSkipped,
            'orders_remaining'        => $prerun ? 0 : $this->countRemainingOnHoldOrders($sessionId),
        ];
    }

    /**
     * Orders this session created that are still On Hold: exactly the D3
     * dedup scope, and what an abandon without the cleanup checkbox leaves
     * behind (WWID-2437 follow-up success notice).
     */
    private function countRemainingOnHoldOrders(string $sessionId): int
    {
        if (!function_exists('wc_get_order')) {
            return 0; // WooCommerce absent: nothing durable to count.
        }

        $remaining = 0;
        $seen = [];
        foreach ((new ImportStagingTable())->getBySession($sessionId) as $row) {
            $orderId = (int) ($row['order_id'] ?? 0);
            if ($orderId <= 0 || isset($seen[$orderId])) {
                continue;
            }
            $seen[$orderId] = true;
            $order = wc_get_order($orderId);
            if ($order instanceof \WC_Order && $order->get_status() === 'on-hold') {
                $remaining++;
            }
        }

        return $remaining;
    }

    /**
     * Cancel the On Hold orders (+ their stored subscriptions) a session's
     * Phase 1 created.
     *
     * Only On Hold orders are eligible: that is both the D3 dedup scope and
     * the only state this engine creates orders in before payment matching.
     * Subscription IDs come from the staged rows (written by
     * SubscriptionCreator at Phase 1), so a batch with no surviving rows
     * cleans up nothing rather than guessing.
     *
     * @return array{0: int, 1: int, 2: int} [ordersCancelled, subscriptionsCancelled, ordersSkipped]
     */
    private function cancelCreatedOrders(string $sessionId): array
    {
        if (!function_exists('wc_get_order')) {
            return [0, 0, 0]; // WooCommerce absent: nothing durable to clean.
        }

        $subsByOrder = [];
        foreach ((new ImportStagingTable())->getBySession($sessionId) as $row) {
            $orderId = (int) ($row['order_id'] ?? 0);
            if ($orderId <= 0) {
                continue;
            }
            $subsByOrder[$orderId] = array_merge(
                $subsByOrder[$orderId] ?? [],
                Json::decodeArray($row['subscription_ids'] ?? null)
            );
        }

        $ordersCancelled = 0;
        $subscriptionsCancelled = 0;
        $ordersSkipped = 0;

        foreach ($subsByOrder as $orderId => $subscriptionIds) {
            $order = wc_get_order($orderId);
            if (!$order instanceof \WC_Order || $order->get_status() !== 'on-hold') {
                $ordersSkipped++;
                continue;
            }

            $orderSubsCancelled = 0;
            foreach (array_unique(array_map('intval', $subscriptionIds)) as $subscriptionId) {
                $subscription = function_exists('wcs_get_subscription') ? wcs_get_subscription($subscriptionId) : false;
                if ($subscription instanceof \WC_Subscription && !$subscription->has_status(['cancelled'])) {
                    $subscription->update_status('cancelled', 'Lockbox batch abandoned before Phase 2.');
                    $orderSubsCancelled++;
                    $subscriptionsCancelled++;
                }
            }

            $order->update_status(
                'cancelled',
                sprintf('Lockbox batch abandoned before Phase 2; %d subscription(s) cancelled with it.', $orderSubsCancelled)
            );
            $ordersCancelled++;
        }

        return [$ordersCancelled, $subscriptionsCancelled, $ordersSkipped];
    }

    /**
     * Resolve a batch_id to its session_id without loading the whole row.
     * Used by the admin clear-session handler, which only knows batch_id.
     */
    public function getSessionByBatch(string $batchId): ?string
    {
        global $wpdb;
        $sessionId = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT session_id FROM {$wpdb->prefix}" . self::TABLE . ' WHERE batch_id = %s LIMIT 1',
                $batchId
            )
        );

        return (is_string($sessionId) && $sessionId !== '') ? $sessionId : null;
    }

    /**
     * Read a session's batch row (status + phase stats). The Review UI uses it
     * to decide whether the "Proceed to Phase 2" gate is armed (status
     * pending_review).
     *
     * @return array<string,mixed>|null The batch row (ARRAY_A), or null when none.
     */
    public function getBatchBySession(string $sessionId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}" . self::TABLE . ' WHERE session_id = %s ORDER BY id DESC LIMIT 1',
                $sessionId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Start the cheque Phase 1 AS chain on the session's EXISTING upload
     * batch row (WWID-2440). The upload endpoint already inserted that row
     * (startRun: real filename, import_flow); inserting a SECOND row at run
     * time orphaned the upload row at 'running'/"Awaiting import run"
     * forever — the duplicate History entry QA reported. One session, one
     * row: the upload row itself walks the full lifecycle.
     *
     * Returns null when the session has no runnable upload row (never
     * uploaded, already pending_review/complete, cleared): the caller turns
     * that into a 409, which also closes the old re-run-after-review hole.
     */
    /**
     * Action Scheduler hook the Phase 2 (Slice 5) chunks fire. Separate from
     * CHUNK_HOOK so the two chains cannot share the same worker slot.
     */
    public const PHASE2_CHUNK_HOOK = 'wicket_import_process_phase2_chunk';

    public function startChainOnUploadBatch(string $sessionId): ?string
    {
        $batch = $this->getBatchBySession($sessionId);
        if ($batch === null || (string) ($batch['status'] ?? '') !== 'running') {
            return null;
        }

        $batchId = (string) ($batch['batch_id'] ?? '');
        if ($batchId === '') {
            return null;
        }

        // A streaming session whose file is still being read must not start a chain, and
        // neither must a flow that cannot run on this site.
        if ($this->fileStateBlock($batch) !== null) {
            return null;
        }
        if ($this->availabilityBlock((string) ($batch['import_flow'] ?? '')) !== null) {
            return null;
        }

        // Single-chain guard: never schedule a second chain for a session that
        // already has a chunk queued. The caller-owned isSessionRunning check
        // is deliberately NOT here: the kick route must be able to re-arm a
        // stalled batch that still has rows marked processing (the recovery
        // path the chunk loop re-processes); run routes check it themselves.
        if ($this->hasPendingChunk($sessionId)) {
            return null;
        }

        // The first chunk of a chain is attempt 2, as before.
        $this->scheduleNextChunk($batchId, $sessionId, 2);

        return $batchId;
    }

    /**
     * Re-open a FAILED batch whose rows are still pending so the chunk chain
     * can be re-armed (package step retry). Only a failed batch with importable
     * rows left is re-openable; a batch that already completed, or one whose
     * rows are all terminal, is not. Returns the batch_id, or null.
     */
    public function reopenFailedBatch(string $sessionId): ?string
    {
        global $wpdb;

        $batch = $this->getBatchBySession($sessionId);
        if ($batch === null || (string) ($batch['status'] ?? '') !== 'failed') {
            return null;
        }

        $batchId = (string) ($batch['batch_id'] ?? '');
        if ($batchId === '') {
            return null;
        }

        if ((new ImportStagingTable())->countImportableInSession($sessionId) === 0) {
            return null;
        }

        $wpdb->update(
            $wpdb->prefix . self::TABLE,
            ['status' => 'running', 'finished_at' => null],
            ['batch_id' => $batchId],
            ['%s', '%s'],
            ['%s']
        );

        return $batchId;
    }

    /**
     * Re-open a COMPLETED or FAILED batch so a package step can retry its
     * failed rows (rate-limit casualties). The caller resets the failed rows to
     * pending first; returns the batch_id when importable rows exist and the
     * batch is in a retryable terminal state, null otherwise.
     */
    public function reopenForRetry(string $sessionId): ?string
    {
        global $wpdb;

        $batch = $this->getBatchBySession($sessionId);
        if ($batch === null) {
            return null;
        }

        $status = (string) ($batch['status'] ?? '');
        if (!in_array($status, ['completed', 'failed'], true)) {
            return null;
        }

        $batchId = (string) ($batch['batch_id'] ?? '');
        if ($batchId === '') {
            return null;
        }

        if ((new ImportStagingTable())->countImportableInSession($sessionId) === 0) {
            return null;
        }

        $wpdb->update(
            $wpdb->prefix . self::TABLE,
            ['status' => 'running', 'finished_at' => null],
            ['batch_id' => $batchId],
            ['%s', '%s'],
            ['%s']
        );

        return $batchId;
    }

    /**
     * Undo a reopenFailedBatch() when the chain could not be re-armed (another
     * caller raced us). Only touches a batch that is currently 'running' with
     * no queued chunk, so it can never clobber a live chain.
     */
    public function rollbackReopenedBatch(string $sessionId): void
    {
        global $wpdb;

        $batch = $this->getBatchBySession($sessionId);
        if ($batch === null || (string) ($batch['status'] ?? '') !== 'running') {
            return;
        }
        if ($this->hasPendingChunk($sessionId)) {
            return;
        }

        $wpdb->update(
            $wpdb->prefix . self::TABLE,
            ['status' => 'failed', 'finished_at' => \current_time('mysql', true)],
            ['batch_id' => (string) $batch['batch_id']],
            ['%s', '%s'],
            ['%s']
        );
    }

    /**
     * Start a Phase 2 run on the most recent batch for $sessionId (which was
     * left in pending_review by the Phase 1 chain). Transitions it to
     * phase2_running, writes phase2_started_at, schedules the first Phase 2
     * chunk, and returns the batch_id.
     *
     * D-LOCKBOX-4: Phase 2 reconciles the session's own imported rows (each
     * against the order Phase 1 created for it); the total is the eligible
     * row count, not a separately staged payment file.
     *
     * @return string|null The batch_id on success, null when no pending_review
     *                     batch exists for the session.
     */
    public function startPhase2(string $sessionId, int $createdByUserId): ?string
    {
        global $wpdb;

        $batch = $this->getBatchBySession($sessionId);
        if ($batch === null || (string) ($batch['status'] ?? '') !== 'pending_review') {
            return null;
        }

        $batchId = (string) ($batch['batch_id'] ?? '');
        if ($batchId === '') {
            return null;
        }

        $staging = new ImportStagingTable();
        $total = $staging->countPhase2Eligible($sessionId);

        $wpdb->update(
            $wpdb->prefix . self::TABLE,
            [
                'status' => 'phase2_running',
                'phase2_total' => $total,
                'phase2_started_at' => \current_time('mysql', true),
            ],
            ['batch_id' => $batchId],
            ['%s', '%d', '%s'],
            ['%s']
        );

        $this->scheduleNextPhase2Chunk($batchId, $sessionId, 1);

        return $batchId;
    }

    /**
     * Reset Phase 2 failed rows for a session and re-schedule the next chunk.
     * Only failed rows re-run; shortfall needs_review rows are a human
     * decision and are never auto-processed (D-LOCKBOX-4 retry semantics).
     * Used by POST /import/session/{id}/retry.
     *
     * Retryable states: 'processing_complete' (the normal drain) and 'failed'
     * WITH a phase2_started_at (the reschedule-cap abort; peer review
     * 2026-08-27: without this the cap-abort outcome has no recovery path).
     * A 'failed' batch that never started Phase 2 is a Phase 1 failure with
     * nothing to resume.
     */
    public function retryPhase2(string $sessionId, int $createdByUserId): ?string
    {
        global $wpdb;

        $batch = $this->getBatchBySession($sessionId);
        if ($batch === null) {
            return null;
        }

        $status = (string) ($batch['status'] ?? '');
        $phase2Started = ($batch['phase2_started_at'] ?? null) !== null;
        if (!in_array($status, ['processing_complete', 'failed'], true) || ($status === 'failed' && !$phase2Started)) {
            return null;
        }

        $batchId = (string) ($batch['batch_id'] ?? '');
        if ($batchId === '') {
            return null;
        }

        $staging = new ImportStagingTable();
        $staging->resetPhase2FailedForRetry($sessionId);

        $wpdb->update(
            $wpdb->prefix . self::TABLE,
            [
                'status' => 'phase2_running',
                'phase2_total' => $staging->countPhase2Eligible($sessionId),
                'phase2_started_at' => \current_time('mysql', true),
                'finished_at' => null,
            ],
            ['batch_id' => $batchId],
            ['%s', '%d', '%s', '%s'],
            ['%s']
        );

        $this->scheduleNextPhase2Chunk($batchId, $sessionId, 1);

        return $batchId;
    }

    /**
     * Aggregate progress for a Phase 2 batch (status + reconciliation tally).
     *
     * @return array{batch_id: string, status: string, counts: array<string,int>, total_rows: int}|null
     */
    public function getPhase2Progress(string $sessionId): ?array
    {
        $batch = $this->getBatchBySession($sessionId);
        if ($batch === null) {
            return null;
        }

        $tally = (new ImportStagingTable())->tallyPhase2($sessionId);
        $counts = [
            'imported'     => $tally['succeeded'],
            'failed'       => $tally['failed'],
            'needs_review' => $tally['needs_review'],
            'pending'      => $tally['pending'],
        ];

        return [
            'batch_id' => (string) ($batch['batch_id'] ?? ''),
            'status' => (string) ($batch['status'] ?? ''),
            'counts' => $counts,
            'total_rows' => (int) ($batch['phase2_total'] ?? 0),
        ];
    }

    /**
     * Live progress for BOTH phases (WWID-2439). The Phase 1 tally columns on
     * the batch row are only written at finishRun, so while a run is in flight
     * the live counts come from the staging table (getImportSummary); Phase 2
     * tallies come from the existing reconciliation tally. Also answers "is
     * this run alive?": a running/phase2_running batch whose newest staging
     * activity predates the stall threshold has a dead Action Scheduler chain
     * (the zombie 'running' rows QA reported), which the UI surfaces instead
     * of a spinner that never ends.
     *
     * Same shape as getPhase2Progress() (batch_id, status, counts,
     * total_rows) plus the additive live keys; it reads the batch row ONCE
     * and keeps getPhase2Progress untouched for its existing callers (this
     * endpoint is polled every 3s per open tab, so the extra queries add up).
     *
     * @return array<string,mixed>|null null when the session has no batch row.
     */
    public function getUnifiedProgress(string $sessionId): ?array
    {
        $batch = $this->getBatchBySession($sessionId);
        if ($batch === null) {
            return null;
        }

        $status = (string) ($batch['status'] ?? '');
        $staging = new ImportStagingTable();
        $tally = $staging->tallyPhase2($sessionId);

        // Legacy shape (getPhase2Progress contract).
        $counts = [
            'imported'     => $tally['succeeded'],
            'failed'       => $tally['failed'],
            'needs_review' => $tally['needs_review'],
            'pending'      => $tally['pending'],
        ];

        // Live Phase 1 tally. Fold email_conflict + skipped_active_membership
        // into needs_review exactly like BatchProcessor::tally and the review
        // screen's summaryCounts so every surface reports the same numbers.
        $summary = $staging->getImportSummary($sessionId);
        $phase1 = [
            'processed' => (int) ($summary['imported'] ?? 0) + (int) ($summary['updated'] ?? 0),
            'failed' => (int) ($summary['failed'] ?? 0),
            'needs_review' => (int) ($summary['needs_review'] ?? 0)
                + (int) ($summary['email_conflict'] ?? 0)
                + (int) ($summary['skipped_active_membership'] ?? 0),
            'pending' => (int) ($summary['pending'] ?? 0),
            'processing' => (int) ($summary['processing'] ?? 0),
        ];

        $live = in_array($status, ['pending', 'running', 'phase2_running'], true);
        $stallSeconds = (int) apply_filters('wicket_import_stall_seconds', self::STALL_SECONDS);
        $stallSeconds = max(60, $stallSeconds);

        // Activity signal, UTC on every source: staging processed_at is
        // stamped by utcNowMysql, and the phase-start columns are written with
        // current_time('mysql', true). Null while terminal (no signal needed).
        $lastActivity = null;
        $stalledSeconds = null;
        if ($live) {
            $candidates = array_filter([
                $staging->lastProcessedAt($sessionId),
                $status === 'phase2_running' ? ($batch['phase2_started_at'] ?? null) : ($batch['phase1_started_at'] ?? null),
            ]);
            $lastActivity = $candidates !== [] ? max($candidates) : null;
            if ($lastActivity !== null) {
                $now = function_exists('wicket_time_get_utc_datetime')
                    ? wicket_time_get_utc_datetime('now')->format('Y-m-d H:i:s')
                    : gmdate('Y-m-d H:i:s');
                $stalledSeconds = max(0, strtotime($now) - (int) strtotime($lastActivity));
            }
        }

        return [
            'batch_id' => (string) ($batch['batch_id'] ?? ''),
            'status' => $status,
            'counts' => $counts,
            'total_rows' => (int) ($batch['phase1_total'] ?? $batch['csv_row_count'] ?? 0),
            'phase' => $status === 'phase2_running' ? 2 : 1,
            'phase1' => $phase1,
            'is_stalled' => $live && $stalledSeconds !== null && $stalledSeconds >= $stallSeconds,
            'stalled_seconds' => $stalledSeconds,
            'last_activity_utc' => $lastActivity,
        ];
    }

    /**
     * Whether a pending Action Scheduler chunk action still exists for this
     * session's batch. The kick path (WWID-2439) requires this to be false:
     * as_schedule_single_action args are positional (batch_id, session_id,
     * attempt), so a match is found by scanning pending chunk actions for the
     * session id. Two tabs kicking the same stalled batch must not schedule a
     * second concurrent chain - claimChunk's single-runner assumption is what
     * the whole engine stands on.
     */
    public function hasPendingChunk(string $sessionId): bool
    {
        if (!function_exists('as_get_scheduled_actions') || !class_exists(\ActionScheduler_Store::class)) {
            return false; // AS absent: nothing pending, and tests drive chunks synchronously.
        }

        // Pending AND in-progress: a worker currently executing a chunk is just
        // as much a live chain as a queued one, and kicking then would start a
        // second concurrent chunk on the same rows.
        $statuses = [
            \ActionScheduler_Store::STATUS_PENDING,
            \ActionScheduler_Store::STATUS_RUNNING,
        ];

        foreach ($statuses as $status) {
            $actions = \as_get_scheduled_actions([
                'hook' => self::CHUNK_HOOK,
                'status' => $status,
                'per_page' => 100,
            ], 'OBJECT');

            foreach ($actions as $action) {
                $args = (array) $action->get_args();
                if (in_array($sessionId, $args, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Process one chunk of a batch. The wicket_import_process_chunk AS callback.
     *
     * Claims up to WICKET_IMPORT_CHUNK_SIZE importable rows, runs processRow on
     * each (advancing it to a terminal status), then schedules the next chunk.
     * When claimChunk returns 0 the batch has no importable rows left and is
     * finished; a false return (DB error) fails the batch closed.
     */
    public function processChunk(string $batchId, string $sessionId, int $attempt = 1): void
    {
        $this->chunkPackageId = '';
        // Story 12: re-read the run's human-readable label from the batch row
        // (generated once in startRun) so every chunk stamps the SAME _batch_id.
        // Read BEFORE claiming so a failed read cannot strand claimed rows, and
        // keep the legacy default (cheque) when the row or its flow is absent
        // (pre-flow rows and synchronous test stubs): the chunk engine was
        // cheque-only before the other flows were added.
        $batch = $this->getBatchBySession($sessionId) ?: [];
        $batchLabel = (string) ($batch['batch_label'] ?? '');
        $flow = isset($batch['import_flow']) && $batch['import_flow'] !== ''
            ? (string) $batch['import_flow']
            : Flows::CHEQUE;

        // A flow whose processor implements ChunkProfile sets its own chunk size,
        // time budget and pause. Every other flow keeps the defaults below.
        $profile = $this->profileFor($flow);

        // File-ready guard: claim no row while a streaming session's file is still
        // being read. The chunk ends and the chain stops; a run or kick starts it again
        // once the file is ready. A session without file_state (cheque, member and every
        // legacy session) is never refused. If the batch row itself could not be read the
        // flow is unknown and the chunk takes the existing path, where claimChunk fails
        // closed on a database error.
        $block = $this->fileStateBlock($batch === [] ? null : $batch, false, $profile !== null);
        if ($block !== null) {
            $this->logger?->warning('The file of this session is not ready; ending the chain without claiming rows.', [
                'batch_id' => $batchId, 'session_id' => $sessionId, 'reason' => $block,
            ]);

            return;
        }

        // Availability: a flow that cannot run on this site ends the batch as failed and
        // leaves its rows pending. The run can start again once the plugin is fixed.
        $unavailable = $this->availabilityBlock($flow);
        if ($unavailable !== null) {
            $this->logger?->error('The flow is not available; ending the batch as failed.', [
                'batch_id' => $batchId, 'session_id' => $sessionId, 'flow' => $flow, 'reason' => $unavailable,
            ]);
            $this->finishRun($batchId, 'failed', []);

            return;
        }

        // A step of a package holds the site's package lock. Every chunk refreshes it. If another
        // package holds the lock now, this chunk stops at once and claims nothing. The step then
        // shows as stalled, and Resume starts it again when the lock is free. A batch without a
        // package marker (cheque, member, a direct upload) never reads the lock.
        $options = $this->batchOptions($batch === [] ? null : $batch);
        $packageId = (string) ($options['package_id'] ?? '');
        $this->chunkPackageId = $packageId;

        // A halted package stops here: no claim, no next chunk. Resume starts the chain again.
        if ($packageId !== '' && (new PackageRepository())->isHalted($packageId)) {
            $this->logger?->info('Package is halted; ending the chain without claiming rows.', [
                'batch_id' => $batchId, 'session_id' => $sessionId, 'package_id' => $packageId,
            ]);

            return;
        }

        if ($packageId !== '' && !PackageLock::touch($packageId)) {
            $this->logger?->warning('Another package holds the lock; ending the chain without claiming rows.', [
                'batch_id' => $batchId, 'session_id' => $sessionId, 'package_id' => $packageId,
            ]);

            return;
        }

        // Reschedule cap (22.3): the chain must terminate within the expected
        // chunk count plus a small headroom. Past it, rows are not reaching a
        // terminal status; abort instead of looping forever. A flow with a
        // profile counts chunks that made no progress instead: a time budget
        // makes a chunk finish fewer rows, so the row-count formula would abort a
        // healthy slow run. Its attempt number resets after a chunk that finished
        // a row (see the end of this method).
        $capExceeded = $profile !== null
            ? $attempt > self::RESCHEDULE_HEADROOM
            : $attempt > $this->maxChunks($batch);
        if ($capExceeded) {
            $this->logger?->error('Reschedule cap exceeded; aborting the batch.', [
                'batch_id' => $batchId, 'session_id' => $sessionId, 'attempt' => $attempt,
            ]);
            $this->finishRun($batchId, 'failed', []);

            return;
        }

        $staging = new ImportStagingTable();
        $chunkSize = $profile !== null
            ? max(1, $profile->chunkSize())
            : (int) apply_filters('wicket_import_chunk_size', WICKET_IMPORT_CHUNK_SIZE);

        $claimed = $staging->claimChunk($sessionId, $chunkSize);

        if ($claimed === false) {
            $this->logger?->error('claimChunk reported a DB error; failing the batch closed.', [
                'batch_id' => $batchId, 'session_id' => $sessionId,
            ]);
            $this->finishRun($batchId, 'failed', []);

            return;
        }

        if ($claimed === 0) {
            // No importable rows remain: Phase 1 is done. The cheque flow lands
            // the batch in pending_review so the Review UI arms the Phase 2
            // gate; every other flow (member / org / bundle) has no review
            // gate and lands completed, like the inline member path.
            //
            // WWID-2437 guard: a clear/abandon that raced this already-scheduled
            // chunk finalized the batch ('cleared'/'abandoned'). The chunk must
            // not resurrect it as pending_review (a ghost batch with no rows).
            $batch = $this->getBatchBySession($sessionId);
            if (($batch['status'] ?? '') !== 'running') {
                return;
            }

            // Tally first, then the cheque extras: preserves the pre-existing
            // evaluation order (tally -> conflicting_roles queries).
            $tallyStats = $this->tally($sessionId, $staging);
            $extra = ['phase1_completed_at' => \current_time('mysql', true)];
            $finalStatus = 'completed';

            // WWID-2629: Phase 1 is the last automated moment a membership is
            // touched, so surface posts left without an MDP external_id here —
            // otherwise the collision/failed flags only show up in wc-logs when
            // someone greps for them, and the MDP shows no "Managed Externally"
            // link with no signal at all. Runs for every flow (the new export
            // flows write memberships too).
            $this->logExternalIdFlagSummary();

            if ($flow === Flows::CHEQUE) {
                $finalStatus = 'pending_review';
                $extra['conflicting_roles'] = $this->conflictingRolesJson($sessionId, $staging);
            }

            $this->finishRun($batchId, $finalStatus, $tallyStats, $extra);

            return;
        }

        // Time budget (flows with a profile only): checked after each row, so a chunk
        // always finishes at least one row and a slow flow always makes progress.
        $deadline = $profile !== null ? microtime(true) + max(0, $profile->timeBudgetSeconds()) : null;
        $finished = 0;

        // Step options: a package step can set a default for a row column that the row
        // leaves empty. A batch without options (every legacy session) passes rows as they are.
        $defaults = $options['defaults'] ?? [];
        $defaults = is_array($defaults) ? $defaults : [];

        $processing = $staging->getProcessingBySession($sessionId);
        foreach ($processing as $position => $row) {
            $stagingId = (int) ($row['id'] ?? 0);
            try {
                // Story 12: the run's human-readable label rides on the row so
                // adapters can stamp _batch_id on orders/subscriptions without
                // widening the generic RowProcessor interface.
                $row['_batch_label'] = $batchLabel;
                if ($defaults !== []) {
                    $row = $this->withDefaults($row, $defaults);
                }
                $result = $this->processRow($row, $flow);
                $staging->updateImportResult($stagingId, $result->status, $result->message);
                if ($result->orderId !== null) {
                    $staging->updateOrderId($stagingId, $result->orderId);
                }
                if ($result->subscriptionIds !== null) {
                    // Persist created subscription IDs so the results CSV and the
                    // /results endpoint report them (WWID-2350).
                    $staging->updateSubscriptionIds($stagingId, $result->subscriptionIds);
                }
            } catch (\Throwable $e) {
                // A processor that checks its availability also stops the batch on a PHP
                // \Error (a missing method or class): every later row would fail the same
                // way. The current row and the claimed rows not reached go back to pending.
                if ($e instanceof \Error && $this->processorFor($flow) instanceof ChecksAvailability) {
                    $this->logger?->error('A row processor threw an Error; stopping the batch.', [
                        'batch_id' => $batchId, 'row_id' => $stagingId, 'error' => $e->getMessage(),
                    ]);
                    $staging->releaseProcessingRows(array_map(
                        static fn (array $remaining): int => (int) ($remaining['id'] ?? 0),
                        array_slice($processing, $position)
                    ));
                    $this->finishRun($batchId, 'failed', []);

                    return;
                }

                // Per-row isolation: a throw marks the row failed and the chunk continues.
                $this->logger?->error('processRow threw; marking the row failed and continuing.', [
                    'batch_id' => $batchId, 'row_id' => $stagingId, 'error' => $e->getMessage(),
                ]);
                $staging->updateImportResult($stagingId, 'failed', 'Chunk processing exception: ' . $e->getMessage());
            }
            ++$finished;

            if ($deadline !== null && microtime(true) >= $deadline) {
                // Out of time: the rows that were claimed and not reached go back to
                // 'pending' for the next chunk.
                $unreached = array_map(
                    static fn (array $unreachedRow): int => (int) ($unreachedRow['id'] ?? 0),
                    array_slice($processing, $position + 1)
                );
                $staging->releaseProcessingRows($unreached);
                break;
            }
        }

        if ($profile === null) {
            $this->scheduleNextChunk($batchId, $sessionId, $attempt + 1);

            return;
        }

        // A chunk that finished a row made progress: its successor starts the no-progress
        // count again at 1. A chunk that finished none counts against the cap.
        $this->scheduleNextChunk(
            $batchId,
            $sessionId,
            $finished > 0 ? 1 : $attempt + 1,
            max(0, $profile->pauseSeconds())
        );
    }

    /**
     * Merge values into a batch's options (the batches.options JSON column).
     *
     * The options hold what the engine needs to know about one run: the package that owns
     * it ('package_id') and the step options that set a default for an empty row column
     * ('defaults'). A batch without options (every legacy session) is never changed.
     *
     * @param array<string,mixed> $patch Keys to set. Other keys stay.
     */
    public function setBatchOptions(string $batchId, array $patch): void
    {
        global $wpdb;

        $table = $wpdb->prefix . self::TABLE;
        $current = $wpdb->get_var($wpdb->prepare("SELECT options FROM {$table} WHERE batch_id = %s", $batchId));
        $options = is_string($current) && $current !== '' ? json_decode($current, true) : [];
        $options = is_array($options) ? $options : [];

        $merged = array_replace($options, $patch);
        if ($merged === $options) {
            return;
        }

        $wpdb->update($table, ['options' => wp_json_encode($merged)], ['batch_id' => $batchId], ['%s'], ['%s']);
    }

    /**
     * The options of a batch row, decoded. Empty for a batch without options.
     *
     * @param array<string,mixed>|null $batch A batch row.
     *
     * @return array<string,mixed>
     */
    public function batchOptions(?array $batch): array
    {
        $raw = $batch['options'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Give a staged row the step options as defaults: a key that the row lacks, or that is
     * empty, takes the option value. A key that the row already has stays as it is. Only
     * scalar options apply.
     *
     * @param array<string,mixed> $row      A staged row.
     * @param array<string,mixed> $defaults Step option defaults.
     *
     * @return array<string,mixed>
     */
    private function withDefaults(array $row, array $defaults): array
    {
        $data = $row['raw_data'] ?? null;
        $data = is_string($data) ? json_decode($data, true) : $data;
        $data = is_array($data) ? $data : [];

        $changed = false;
        foreach ($defaults as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $have = $data[$key] ?? null;
            if ($have === null || $have === '') {
                $data[$key] = $value;
                $changed = true;
            }
        }

        if ($changed) {
            $row['raw_data'] = wp_json_encode($data);
        }

        return $row;
    }

    /**
     * Whether a session's file is ready for a run to start or continue.
     *
     * A streaming ingest writes the session's rows as 'pending' and 'valid' before it
     * has read the whole file, so only this guard keeps a half-loaded file from being
     * claimed. It returns null when the run may go ahead, or the reason it may not:
     * FILE_NOT_READY (file_state is uploading, ingesting or failed) or
     * FILE_STATE_UNREADABLE (the batch row could not be read and the flow needs the
     * guard).
     *
     * Only a streaming session (file_state set) or a flow with a ChunkProfile is
     * guarded. A batch row without the file_state column, or with a NULL value, is a
     * legacy session and counts as ready, so the cheque and member flows never see a
     * refusal. A database read error fails closed only when the caller knows the flow
     * needs the guard: with an unread batch row the flow is otherwise unknown.
     *
     * @param array<string,mixed>|null $batch      The session's batch row, or null when there is none or the read failed.
     * @param bool                     $readFailed True when the batch read ended in a database error.
     * @param bool                     $guardedFlow True when the flow has a ChunkProfile.
     */
    public function fileStateBlock(?array $batch, bool $readFailed = false, bool $guardedFlow = false): ?string
    {
        if ($batch === null) {
            return $readFailed && $guardedFlow ? self::FILE_STATE_UNREADABLE : null;
        }

        $state = $batch['file_state'] ?? null;
        if ($state === null || $state === '' || $state === 'ready') {
            return null;
        }

        return self::FILE_NOT_READY;
    }

    /**
     * Read a session's batch row and decide whether its file is ready for a step of
     * the given flow. See fileStateBlock().
     */
    public function fileBlockForSession(string $sessionId, string $flow): ?string
    {
        global $wpdb;

        $batch = $this->getBatchBySession($sessionId);
        $readFailed = $batch === null && (string) ($wpdb->last_error ?? '') !== '';

        return $this->fileStateBlock($batch, $readFailed, $this->flowHasProfile($flow));
    }

    /**
     * True when the row processor of the flow implements ChunkProfile.
     */
    public function flowHasProfile(string $flow): bool
    {
        return $this->profileFor($flow) !== null;
    }

    /**
     * The ChunkProfile of a flow's row processor, or null when the flow has none.
     */
    private function profileFor(string $flow): ?ChunkProfile
    {
        $processor = $this->processorFor($flow);

        return $processor instanceof ChunkProfile ? $processor : null;
    }

    /**
     * The row processor of a flow: the one registered on this engine, then the one of a
     * flow registered with FlowRegistry, then the constructor default (the cheque flow).
     */
    private function processorFor(string $flow): ?RowProcessor
    {
        return $this->flowProcessors[$flow]
            ?? FlowRegistry::find($flow)?->processor()
            ?? $this->rowProcessor;
    }

    /**
     * Why a flow cannot run on this site, or null when it can.
     *
     * A flow is unavailable when its processor or its registered Flow implements
     * ChecksAvailability and says so. The shipped flows implement nothing, so this is
     * null for cheque and member. The message names the missing part.
     */
    public function availabilityBlock(string $flow): ?string
    {
        $processor = $this->processorFor($flow);
        if ($processor instanceof ChecksAvailability && !$processor->isAvailable()) {
            return $processor->unavailableMessage();
        }

        $registered = FlowRegistry::find($flow);
        if ($registered !== null && !$registered->isAvailable()) {
            return $registered->unavailableMessage();
        }

        return null;
    }

    /**
     * Delegate one row to the RowProcessor registered for the batch's flow
     * (falling back to the constructor-injected default). Returns the
     * processor's outcome (status + optional order_id + message) for
     * processChunk to apply. With no processor configured the row fails closed
     * (the engine was constructed without an adapter).
     *
     * @param array<string,mixed> $row Staged row.
     */
    private function processRow(array $row, string $flow = Flows::MEMBER): RowResult
    {
        $processor = $this->processorFor($flow);
        if ($processor === null) {
            return RowResult::failed('No row processor configured for this batch.');
        }

        return $processor->process($row);
    }

    /**
     * Schedule the next chunk action via Action Scheduler. No-op when AS is not
     * available (unit tests, or a stack without WooCommerce Subscriptions), so
     * the engine is callable without a live scheduler; tests drive the chain
     * synchronously by calling processChunk directly.
     */
    private function scheduleNextChunk(string $batchId, string $sessionId, int $nextAttempt, int $delaySeconds = 0): void
    {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }

        // A chunk that was running when the package was halted schedules no next chunk.
        if ($this->chunkPackageId !== '' && (new PackageRepository())->isHalted($this->chunkPackageId)) {
            return;
        }

        \as_schedule_single_action(time() + $delaySeconds, self::CHUNK_HOOK, [$batchId, $sessionId, $nextAttempt]);
    }

    /**
     * The maximum chunk actions a run may consume (22.3):
     * ceil(phase1_total / chunk size) + headroom.
     */
    private function maxChunks(array $batch): int
    {
        $total = (int) ($batch['phase1_total'] ?? 0);
        $chunkSize = (int) apply_filters('wicket_import_chunk_size', WICKET_IMPORT_CHUNK_SIZE);

        return (int) ceil($total / max(1, $chunkSize)) + self::RESCHEDULE_HEADROOM;
    }

    /**
     * The conflicting_roles JSON (22.4): the rows a human must reconcile
     * before Phase 2, as [{row_index, reason}] for the session's needs_review
     * rows (e.g. order created but subscription failed, D3 collision skips).
     * Null when none, so the column stays clean.
     */
    private function conflictingRolesJson(string $sessionId, ImportStagingTable $staging): ?string
    {
        $rows = $staging->getByImportStatus($sessionId, ['needs_review']);
        if ($rows === []) {
            return null;
        }

        $conflicts = array_values(array_map(static fn (array $row): array => [
            'row_index' => (int) ($row['row_index'] ?? 0),
            'reason' => (string) ($row['import_message'] ?? ''),
        ], $rows));

        return wp_json_encode($conflicts) ?: null;
    }

    /**
     * Log a summary of membership posts left without an MDP external_id
     * (collision or PATCH-failed flag), WWID-2629.
     *
     * external_id is the WP membership post ID and the MDP holds a unique index
     * on it per membership type, so a foreign record squatting on our post ID
     * (typically a QA install sharing the MDP staging tenant) leaves the post
     * unlinked while everything else about the row looks healthy. The flags are
     * rare by construction, so the meta_key scan stays cheap.
     */
    private function logExternalIdFlagSummary(): void
    {
        global $wpdb;

        $flagKeys = ['_wicket_membership_external_id_collision', '_wicket_membership_external_id_failed'];
        $placeholders = implode(',', array_fill(0, count($flagKeys), '%s'));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
        $flagged = (int) $wpdb->get_var($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            "SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm WHERE pm.meta_key IN ({$placeholders})",
            ...$flagKeys
        ));

        if ($flagged === 0) {
            return;
        }

        $this->logger?->warning(
            sprintf(
                '%1$d membership post(s) carry an external_id collision or failed flag and have no MDP link. Review with: wp wicket-mship external-id repair --dry-run',
                $flagged
            ),
            ['flagged_posts' => $flagged]
        );
    }

    /**
     * Process one Phase 2 chunk (D-LOCKBOX-4). The
     * wicket_import_process_phase2_chunk AS callback. Claims a bounded chunk
     * of imported rows with an order, reconciles each against its own order
     * via the PaymentReconciler, advances status, then self-schedules.
     */
    public function processPhase2Chunk(string $batchId, string $sessionId, int $attempt = 1): void
    {
        if ($attempt > $this->maxPhase2Chunks($sessionId)) {
            $this->logger?->error('Phase 2 reschedule cap exceeded; aborting.', [
                'batch_id' => $batchId, 'session_id' => $sessionId, 'attempt' => $attempt,
            ]);
            $this->finishRun($batchId, 'failed', []);

            return;
        }

        $staging = new ImportStagingTable();
        $chunkSize = (int) apply_filters('wicket_import_chunk_size', WICKET_IMPORT_CHUNK_SIZE);
        $claimed = $staging->claimPhase2Chunk($sessionId, $chunkSize);

        if ($claimed === false) {
            $this->logger?->error('Phase 2 claimChunk DB error; aborting.', [
                'batch_id' => $batchId, 'session_id' => $sessionId,
            ]);
            $this->finishRun($batchId, 'failed', []);

            return;
        }

        if ($claimed === 0) {
            // Phase 2 drained: persist the reconciliation tally onto the batch.
            $tally = $staging->tallyPhase2($sessionId);
            // WWID-2772: only held rows mean attention. Phase-1 tallies count:
            // its failed/review rows stay unresolved on the batch even when
            // the reconciliation itself is clean.
            $batch = $this->getBatchBySession($sessionId);
            $held = (int) ($batch['phase1_failed'] ?? 0)
                + (int) ($batch['phase1_needs_review'] ?? 0)
                + (int) $tally['failed']
                + (int) $tally['needs_review'];
            $this->finishRun($batchId, $held === 0 ? 'completed' : 'processing_complete', [
                'phase2_succeeded'    => $tally['succeeded'],
                'phase2_failed'       => $tally['failed'],
                'phase2_needs_review' => $tally['needs_review'],
            ], [
                'phase2_completed_at' => \current_time('mysql', true),
            ]);

            return;
        }

        $reconciler = new PaymentReconciler($this->logger);
        foreach ($staging->getPhase2ProcessingBySession($sessionId) as $row) {
            $stagingId = (int) ($row['id'] ?? 0);
            try {
                $data = $this->decode($row['raw_data'] ?? null);
                $orderId = (int) ($row['order_id'] ?? 0);
                $order = $orderId > 0 && function_exists('wc_get_order') ? wc_get_order($orderId) : false;

                if ($order === false) {
                    $staging->updateReconciliation(
                        $stagingId,
                        'failed',
                        sprintf('No On Hold order for this record: order #%d no longer exists.', $orderId),
                        null,
                        null,
                        null
                    );
                    continue;
                }

                $orderStatus = (string) $order->get_status();
                if ($orderStatus !== 'on-hold') {
                    // Already processed outside this run (manual admin action,
                    // or a prior run before a retry reset): terminal 'skipped'
                    // so the row can NEVER re-enter the claim pool. Amounts stay
                    // NULL (Phase 2 did not reconcile it), the message explains.
                    if (in_array($orderStatus, ['processing', 'completed'], true)) {
                        $staging->updateReconciliation(
                            $stagingId,
                            'skipped',
                            sprintf('Order #%d was already processed before Phase 2; skipped.', $orderId),
                            null,
                            null,
                            null
                        );
                    } else {
                        $staging->updateReconciliation(
                            $stagingId,
                            'failed',
                            sprintf('Order #%d is %s; only On Hold orders reconcile.', $orderId, $orderStatus),
                            null,
                            null,
                            null
                        );
                    }
                    continue;
                }

                $result = $reconciler->reconcile($order, $data);
                $staging->updateReconciliation(
                    $stagingId,
                    $result->status,
                    $result->message,
                    $result->paymentAmount,
                    $result->expectedAmount,
                    $result->discrepancyAmount
                );
                if ($result->subscriptionIds !== []) {
                    $staging->updateSubscriptionIds($stagingId, $result->subscriptionIds);
                }
            } catch (\Throwable $e) {
                $this->logger?->error('Reconciliation threw; marking the row failed and continuing.', [
                    'batch_id' => $batchId, 'row_id' => $stagingId, 'error' => $e->getMessage(),
                ]);
                $staging->updateReconciliation(
                    $stagingId,
                    'failed',
                    'Chunk processing exception: ' . $e->getMessage(),
                    null,
                    null,
                    null
                );
            }
        }

        $this->scheduleNextPhase2Chunk($batchId, $sessionId, $attempt);
    }

    private function scheduleNextPhase2Chunk(string $batchId, string $sessionId, int $attempt): void
    {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }
        \as_schedule_single_action(time(), self::PHASE2_CHUNK_HOOK, [$batchId, $sessionId, $attempt + 1]);
    }

    private function maxPhase2Chunks(string $sessionId): int
    {
        $batch = $this->getBatchBySession($sessionId);
        $total = (int) ($batch['phase2_total'] ?? 0);
        $chunkSize = (int) apply_filters('wicket_import_chunk_size', WICKET_IMPORT_CHUNK_SIZE);

        return (int) ceil($total / max(1, $chunkSize)) + self::RESCHEDULE_HEADROOM;
    }

    /**
     * Decode the raw_data JSON blob on a payment row. Centralized + forgiving
     * so a malformed blob never fatals the chunk.
     *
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
     * Map a session's import-status summary into finishRun's stats shape.
     *
     * @return array<string,int>
     */
    private function tally(string $sessionId, ImportStagingTable $staging): array
    {
        $s = $staging->getImportSummary($sessionId);

        return [
            'phase1_succeeded'    => ($s['imported'] ?? 0) + ($s['updated'] ?? 0),
            'phase1_failed'       => $s['failed'] ?? 0,
            'phase1_needs_review' => ($s['needs_review'] ?? 0) + ($s['email_conflict'] ?? 0) + ($s['skipped_active_membership'] ?? 0),
        ];
    }
}
