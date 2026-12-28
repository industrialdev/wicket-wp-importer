<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Package;

use WicketImporter\BulkImport\Flows;
use WicketImporter\BulkImport\UploadStager;
use WicketImporter\WicketImporter as Plugin;
use WP_Error;
use WP_REST_Request;

/**
 * Orchestration for import packages: an ordered set of steps that together
 * form one migration (e.g. bundle -> org -> member -> subscription -> link).
 *
 * This is the layer the wizard talks to. It owns NO import logic: an import
 * step is a staged session run through the importer's Action Scheduler chunk
 * engine (the flow's RowProcessor decides what a row becomes), and an external
 * step (subscription hand-off, linking tool, ...) is either run by a handler
 * registered via `wicket_import_package_step_handlers` or reported complete by
 * the wizard through reportStep().
 *
 * State machine:
 *   step:    pending -> running -> completed | failed | skipped
 *   package: pending -> in_progress -> completed | failed
 *
 * Step status for import steps is DERIVED from the session's batch + staged
 * rows on every read (syncStep), so the package never disagrees with the
 * engine. External steps keep whatever the handler/report wrote.
 *
 * Ordering: explicit `depends_on` step IDs, plus type-level dependencies
 * (`wicket_import_package_type_dependencies`, default: member requires every
 * bundle step in the package) — a type dependency only binds when a step of
 * that type exists in the package, so a package without bundles is unaffected.
 */
final class PackageService
{
    /**
     * Default type-level dependencies, applied only when a step of the required
     * type exists in the same package (so a package without bundles is
     * unaffected). Mirrors the migration order: bundles and orgs before
     * members, members before subscription import, subscriptions before
     * linking. Override with wicket_import_package_type_dependencies.
     */
    private const DEFAULT_TYPE_DEPENDENCIES = [
        'member' => ['bundle'],
        'individual' => ['bundle'],
        'subscription' => ['bundle', 'org', 'individual', 'member'],
        'link' => ['bundle', 'org', 'individual', 'member', 'subscription'],
    ];

    public function __construct(private readonly PackageRepository $repository) {}

    /**
     * Create an empty package.
     *
     * @param array<string,mixed> $metadata Free-form wizard state.
     *
     * @return array<string,mixed>
     */
    public function createPackage(string $name, array $metadata = []): array
    {
        $package = $this->repository->createPackage($name, get_current_user_id(), $metadata);
        $this->log('Import package created.', ['package_id' => $package['package_id'] ?? '', 'name' => $name]);

        return $package;
    }

    /**
     * Add a step to a package.
     *
     * An import step (flow member | org | bundle) requires $upload — the REST
     * request carrying the CSV; the file is staged immediately under its own
     * session and stays pending until the step runs. Any other step type is
     * external: it stores config only and is executed by a registered handler
     * or reported complete by the wizard.
     *
     * @param array<string,mixed> $params label, depends_on, config.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function addStep(string $packageId, string $type, array $params, ?WP_REST_Request $upload = null): array|WP_Error
    {
        $package = $this->repository->getPackage($packageId);
        if ($package === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $type = trim($type);
        if ($type === '') {
            return $this->error('package_step_invalid_type', __('A step type is required.', 'wicket-wp-importer'), 400);
        }

        if (!Flows::isPackageImportFlow($type) && !in_array($type, $this->externalTypes(), true)) {
            return $this->error(
                'package_step_invalid_type',
                sprintf(
                    'Unknown step type "%s". Use an import flow (member, org, bundle), an external type (subscription, link) or register a handler via wicket_import_package_step_handlers.',
                    $type
                ),
                400
            );
        }

        $label = trim((string) ($params['label'] ?? ''));
        if ($label === '') {
            $label = $type;
        }

        $dependsOn = array_values(array_unique(array_map('intval', (array) ($params['depends_on'] ?? []))));
        $existingIds = array_map(static fn (array $s): int => (int) $s['id'], $this->repository->getSteps($packageId));
        foreach ($dependsOn as $depId) {
            if (!in_array($depId, $existingIds, true)) {
                return $this->error(
                    'package_step_invalid_dependency',
                    sprintf('depends_on references step %d, which is not a step of this package.', $depId),
                    400
                );
            }
        }

        $config = is_array($params['config'] ?? null) ? $params['config'] : [];

        $sessionId = null;
        $batchId = null;

        if (Flows::isPackageImportFlow($type)) {
            if ($upload === null) {
                return $this->error(
                    'package_step_file_required',
                    sprintf('A CSV file is required for a %s step.', $type),
                    400
                );
            }

            // Package steps stage their sessions up front; the package runner is
            // what serializes execution, so the one-active-session upload gate
            // does not apply here.
            $staged = (new UploadStager(Plugin::get_instance()->Logger()))
                ->stage($upload, $type, capAtInlineMax: false, bypassActiveSessionGate: true);
            if (is_wp_error($staged)) {
                return $staged;
            }

            $sessionId = (string) $staged['session_id'];
            $batchId = (string) $staged['batch_id'];
        }

        $step = $this->repository->addStep($packageId, [
            'step_type'  => $type,
            'label'      => $label,
            'depends_on' => $dependsOn,
            'config'     => $config,
            'session_id' => $sessionId,
            'batch_id'   => $batchId,
        ]);

        if ($step === [] || empty($step['id'])) {
            // The insert failed after staging: clean up the staged session so
            // it does not linger as an orphan.
            if ($sessionId !== null) {
                Plugin::get_instance()->StagingTable()->deleteSession($sessionId);
            }

            return $this->error('package_step_create_failed', __('The step could not be stored.', 'wicket-wp-importer'), 500);
        }

        $this->log('Import package step added.', [
            'package_id' => $packageId,
            'step_id'    => $step['id'] ?? 0,
            'step_type'  => $type,
            'session_id' => $sessionId,
        ]);

        return $this->getPackage($packageId) ?? $step;
    }

    /**
     * Read a package with its steps, synced against the engine, or null.
     *
     * @return array<string,mixed>|null
     */
    public function getPackage(string $packageId): ?array
    {
        $package = $this->repository->getPackage($packageId);
        if ($package === null) {
            return null;
        }

        $steps = $this->syncSteps($packageId);
        $package['status'] = $this->syncPackageStatus($package, $steps);
        $package['steps'] = $this->shapeStepsForOutput($steps);

        return $package;
    }

    /**
     * List packages (most recent first), synced.
     *
     * @return list<array<string,mixed>>
     */
    public function listPackages(int $limit = 20): array
    {
        $packages = [];
        foreach ($this->repository->listPackages($limit) as $package) {
            $steps = $this->syncSteps($package['package_id']);
            $package['status'] = $this->syncPackageStatus($package, $steps);
            $package['steps'] = $this->shapeStepsForOutput($steps);
            $packages[] = $package;
        }

        return $packages;
    }

    /**
     * Delete a package and its step rows. Staged sessions are left untouched
     * (they are cleared through the session DELETE route if wanted).
     */
    public function deletePackage(string $packageId): bool
    {
        if ($this->repository->getPackage($packageId) === null) {
            return false;
        }
        $this->repository->deletePackage($packageId);

        return true;
    }

    /**
     * Run one step.
     *
     * Import steps: start the chunked Action Scheduler chain on the step's
     * staged session. External steps: call the registered handler (filter
     * `wicket_import_package_step_handlers`, map type => callable receiving
     * ($step, $package)); without a handler the step is marked running and
     * waits for POST .../report.
     *
     * @return array<string,mixed>|WP_Error The synced package.
     */
    public function runStep(string $packageId, int $stepId): array|WP_Error
    {
        $package = $this->repository->getPackage($packageId);
        if ($package === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $steps = $this->syncSteps($packageId);
        $step = $this->findStep($steps, $stepId);
        if ($step === null) {
            return $this->error('package_step_not_found', __('Import package step not found.', 'wicket-wp-importer'), 404);
        }

        if ($step['status'] === 'running') {
            // An import step whose chunk chain died (wp-cron miss) can be
            // resumed here: running + batch running + no queued chunk + no
            // claimed rows means nothing is in flight, so re-arm the chain.
            $resumable = Flows::isPackageImportFlow($step['step_type']) && $this->isImportStepResumable($step);
            if (!$resumable) {
                return $this->error('package_step_running', __('This step is already running.', 'wicket-wp-importer'), 409);
            }
        }
        if (in_array($step['status'], ['completed', 'skipped'], true)) {
            return $this->error('package_step_completed', __('This step has already completed.', 'wicket-wp-importer'), 409);
        }

        $blockedBy = $this->blockingDependencies($steps, $step);
        if ($blockedBy !== []) {
            return $this->error(
                'package_step_blocked',
                sprintf(
                    'This step is blocked by unfinished step(s): %s.',
                    implode(', ', $blockedBy)
                ),
                409,
                ['blocked_by' => $blockedBy]
            );
        }

        $result = Flows::isPackageImportFlow($step['step_type'])
            ? $this->startImportStep($step)
            : $this->startExternalStep($package, $step);

        if (is_wp_error($result)) {
            return $result;
        }

        return $this->getPackage($packageId) ?? $package;
    }

    /**
     * Advance a package: start the next step in position order and return the
     * synced package. Strictly sequential — the first step that is not yet
     * completed/skipped decides: if it is running or blocked, nothing starts
     * (a later step with no explicit depends_on never overtakes it). One step
     * per call; the wizard polls and calls advance again as each completes,
     * which keeps the package ordered and makes a reload mid-run harmless.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function advance(string $packageId): array|WP_Error
    {
        $package = $this->repository->getPackage($packageId);
        if ($package === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $steps = $this->syncSteps($packageId);

        foreach ($steps as $step) {
            if (in_array($step['status'], ['completed', 'skipped'], true)) {
                continue;
            }

            // The first unfinished step decides. If it is already running, or
            // failed (waiting for the operator to remove it), nothing starts.
            if ($step['status'] !== 'pending') {
                break;
            }
            if ($this->blockingDependencies($steps, $step) !== []) {
                break;
            }

            $result = Flows::isPackageImportFlow($step['step_type'])
                ? $this->startImportStep($step)
                : $this->startExternalStep($package, $step);

            if (is_wp_error($result)) {
                return $result;
            }

            break;
        }

        return $this->getPackage($packageId) ?? $package;
    }

    /**
     * Remove a step from a package. Its staged session is left untouched (clear
     * it through DELETE /import/session/{id} if wanted) so the step can be
     * replaced with a fresh upload after a failure.
     *
     * @return array<string,mixed>|WP_Error The synced package.
     */
    public function deleteStep(string $packageId, int $stepId): array|WP_Error
    {
        if ($this->repository->getPackage($packageId) === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $steps = $this->syncSteps($packageId);
        $step = $this->findStep($steps, $stepId);
        if ($step === null) {
            return $this->error('package_step_not_found', __('Import package step not found.', 'wicket-wp-importer'), 404);
        }

        // Never delete a step whose import chain is still in flight: its chunk
        // chain would keep running unsupervised and the next step could start
        // on top of it.
        if (Flows::isPackageImportFlow($step['step_type'])) {
            $sessionId = (string) ($step['session_id'] ?? '');
            if ($sessionId !== '') {
                $plugin = Plugin::get_instance();
                if ($plugin->BatchProcessor()->hasPendingChunk($sessionId) || $plugin->StagingTable()->isSessionRunning($sessionId)) {
                    return $this->error(
                        'package_step_running',
                        __('This step has an import run in flight; wait for it to finish before deleting the step.', 'wicket-wp-importer'),
                        409
                    );
                }
            }
        }

        $this->repository->deleteStep($packageId, $stepId);

        return $this->getPackage($packageId) ?? [];
    }

    /**
     * Report the outcome of an external step (the wizard ran the tool itself:
     * Woo's subscription importer, the linking tool, ...).
     *
     * Import steps refuse reports: their status comes from the engine.
     *
     * @param array<string,mixed>|null $summary Free-form result (counts, notes).
     *
     * @return array<string,mixed>|WP_Error The synced package.
     */
    public function reportStep(string $packageId, int $stepId, string $status, ?array $summary = null): array|WP_Error
    {
        if (!in_array($status, ['completed', 'failed', 'skipped'], true)) {
            return $this->error(
                'package_step_invalid_status',
                __('Status must be completed, failed or skipped.', 'wicket-wp-importer'),
                400
            );
        }

        $steps = $this->syncSteps($packageId);
        $step = $this->findStep($steps, $stepId);
        if ($step === null) {
            if ($this->repository->getPackage($packageId) === null) {
                return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
            }

            return $this->error('package_step_not_found', __('Import package step not found.', 'wicket-wp-importer'), 404);
        }
        if (Flows::isPackageImportFlow($step['step_type'])) {
            return $this->error(
                'package_step_import_managed',
                __('Import steps report their own status from the import engine.', 'wicket-wp-importer'),
                409
            );
        }

        if (!in_array($step['status'], ['running', 'failed', 'pending'], true)) {
            return $this->error(
                'package_step_completed',
                __('This step has already finished; its outcome cannot be reported again.', 'wicket-wp-importer'),
                409
            );
        }

        // A pending external step may only be SKIPPED (skip a tool step without
        // running it); completed/failed require the step to have been started.
        if ($step['status'] === 'pending' && $status !== 'skipped') {
            return $this->error(
                'package_step_not_running',
                __('Start the step first (run or advance), then report its outcome, or report it as skipped.', 'wicket-wp-importer'),
                409
            );
        }

        $this->repository->updateStep($stepId, [
            'status'         => $status,
            'result_summary' => $summary,
            'finished_at'    => current_time('mysql', true),
        ]);

        return $this->getPackage($packageId) ?? [];
    }

    /**
     * Sync every step of a package with the engine and return the fresh list.
     *
     * @return list<array<string,mixed>>
     */
    private function syncSteps(string $packageId): array
    {
        $steps = $this->repository->getSteps($packageId);

        foreach ($steps as $index => $step) {
            if (!Flows::isPackageImportFlow($step['step_type'])) {
                continue;
            }
            $steps[$index] = $this->syncImportStep($step);
        }

        return $steps;
    }

    /**
     * Derive an import step's status from its session's batch + staged rows,
     * persisting a transition when one is found.
     *
     * @param array<string,mixed> $step
     *
     * @return array<string,mixed>
     */
    private function syncImportStep(array $step): array
    {
        $sessionId = (string) ($step['session_id'] ?? '');
        if ($sessionId === '') {
            return $step;
        }

        // Terminal states are final: nothing to derive.
        if (in_array($step['status'], ['completed', 'failed', 'skipped'], true)) {
            return $step;
        }

        $plugin = Plugin::get_instance();
        $batch = $plugin->BatchProcessor()->getBatchBySession($sessionId);
        $summary = $plugin->StagingTable()->getImportSummary($sessionId);

        // Only valid/warning rows are claimable; invalid rows stay 'pending'
        // forever and must not hold the step in a running state.
        $importablePending = $plugin->StagingTable()->countImportableInSession($sessionId);
        $processing = (int) ($summary['processing'] ?? 0);
        $batchStatus = (string) ($batch['status'] ?? '');
        $started = !empty($step['started_at']);

        $newStatus = $step['status'];
        $summaryOut = null;

        if ($processing > 0) {
            $newStatus = 'running';
        } elseif (in_array($batchStatus, ['failed', 'abandoned', 'cleared'], true)) {
            // Engine abort / cleared session: the step failed even if rows are
            // still pending (a package retry can re-open the batch).
            $summaryOut = $this->importResultSummary($summary);
            $newStatus = 'failed';
        } elseif (in_array($batchStatus, ['completed', 'pending_review'], true)) {
            // The run finished. A run where nothing succeeded is a failed step:
            // an all-invalid or all-failed file must not unblock dependents.
            $summaryOut = $this->importResultSummary($summary);
            $succeeded = $summaryOut['imported'] + $summaryOut['updated'] + $summaryOut['skipped'];
            $newStatus = $succeeded === 0 ? 'failed' : 'completed';
        } elseif ($importablePending > 0) {
            // Importable rows still pending: uploaded but not started, or the
            // chain is between chunks. started_at (written when the step is
            // run) tells the two apart.
            $newStatus = $started ? 'running' : 'pending';
        } elseif ($started) {
            // Started, nothing importable and nothing processing, batch still
            // 'running'. If no chunk is queued the chain is dead (e.g. the
            // stale-claim reaper drained claimed rows to needs_review after a
            // fatal): finalise the batch so the step leaves 'running'.
            if (!$plugin->BatchProcessor()->hasPendingChunk($sessionId)) {
                $plugin->BatchProcessor()->finishRunBySession($sessionId, 'completed');
                $summary = $plugin->StagingTable()->getImportSummary($sessionId);
                $summaryOut = $this->importResultSummary($summary);
                $succeeded = $summaryOut['imported'] + $summaryOut['updated'] + $summaryOut['skipped'];
                $newStatus = $succeeded === 0 ? 'failed' : 'completed';
            } else {
                $newStatus = 'running';
            }
        } else {
            // Never started and nothing importable (e.g. every row flagged
            // invalid at validation): still pending until it is run.
            $newStatus = 'pending';
        }

        $fields = [];
        if ($newStatus !== $step['status']) {
            $fields['status'] = $newStatus;
            if ($newStatus === 'running' && empty($step['started_at'])) {
                $fields['started_at'] = current_time('mysql', true);
            }
            if (in_array($newStatus, ['completed', 'failed'], true)) {
                $fields['finished_at'] = current_time('mysql', true);
            }
        }
        if ($summaryOut !== null && $summaryOut !== $step['result_summary']) {
            $fields['result_summary'] = $summaryOut;
        }

        if ($fields !== []) {
            $this->repository->updateStep((int) $step['id'], $fields);
            $step = array_merge($step, $fields);
        }

        return $step;
    }

    /**
     * Start an import step's chunked run.
     *
     * @param array<string,mixed> $step
     */
    private function startImportStep(array $step): true|WP_Error
    {
        $sessionId = (string) ($step['session_id'] ?? '');
        if ($sessionId === '') {
            return $this->error('package_step_no_session', __('This import step has no staged session.', 'wicket-wp-importer'), 409);
        }

        $plugin = Plugin::get_instance();
        $batchProcessor = $plugin->BatchProcessor();

        // Single-chain guard: never schedule a second chain while one is
        // queued or a worker holds claimed rows.
        if ($batchProcessor->hasPendingChunk($sessionId) || $plugin->StagingTable()->isSessionRunning($sessionId)) {
            return $this->error('package_step_running', __('This step is already queued or running.', 'wicket-wp-importer'), 409);
        }

        $batchId = $batchProcessor->startChainOnUploadBatch($sessionId);

        // A failed step whose rows are still pending is re-runnable: re-open
        // the batch and arm the chain again. Terminal rows are never re-run.
        if ($batchId === null && $step['status'] === 'failed' && $batchProcessor->reopenFailedBatch($sessionId) !== null) {
            $batchId = $batchProcessor->startChainOnUploadBatch($sessionId);
            if ($batchId === null) {
                // Another caller won the race after the re-open: put the batch
                // back to failed so the step does not appear to run forever.
                $batchProcessor->rollbackReopenedBatch($sessionId);
            }
        }

        if ($batchId === null) {
            return $this->error(
                'package_step_run_unavailable',
                __('No runnable upload batch exists for this step; it may have run already or its session was cleared. Delete the step and add it again with a fresh file.', 'wicket-wp-importer'),
                409
            );
        }

        $this->repository->updateStep((int) $step['id'], [
            'status'      => 'running',
            'batch_id'    => $batchId,
            'started_at'  => current_time('mysql', true),
            'finished_at' => null,
        ]);

        return true;
    }

    /**
     * True when a running import step can be re-armed: its batch is still
     * 'running', nothing is queued and no worker holds claimed rows (a stalled
     * chain after a wp-cron miss).
     *
     * @param array<string,mixed> $step
     */
    private function isImportStepResumable(array $step): bool
    {
        $sessionId = (string) ($step['session_id'] ?? '');
        if ($sessionId === '') {
            return false;
        }

        $plugin = Plugin::get_instance();
        $batch = $plugin->BatchProcessor()->getBatchBySession($sessionId);
        if ((string) ($batch['status'] ?? '') !== 'running') {
            return false;
        }

        return !$plugin->BatchProcessor()->hasPendingChunk($sessionId)
            && !$plugin->StagingTable()->isSessionRunning($sessionId)
            && $plugin->StagingTable()->countImportableInSession($sessionId) > 0;
    }

    /**
     * Step types that are NOT import flows: executed by a registered handler
     * (wicket_import_package_step_handlers) or reported by the wizard.
     *
     * @return list<string>
     */
    private function externalTypes(): array
    {
        $types = apply_filters('wicket_import_package_external_step_types', ['subscription', 'link']);
        $types = is_array($types) ? $types : [];

        $handlers = apply_filters('wicket_import_package_step_handlers', []);
        if (is_array($handlers)) {
            $types = array_merge($types, array_keys($handlers));
        }

        return array_values(array_unique(array_filter($types, 'is_string')));
    }

    /**
     * Start an external step: call its registered handler when one exists,
     * otherwise mark it running so the wizard can execute it and report back.
     *
     * @param array<string,mixed> $package
     * @param array<string,mixed> $step
     */
    private function startExternalStep(array $package, array $step): true|WP_Error
    {
        $handlers = apply_filters('wicket_import_package_step_handlers', []);
        $handler = is_array($handlers) ? ($handlers[$step['step_type']] ?? null) : null;

        $this->repository->updateStep((int) $step['id'], [
            'status'         => 'running',
            'started_at'     => current_time('mysql', true),
            'finished_at'    => null,
            'result_summary' => null,
        ]);

        if (!is_callable($handler)) {
            // No handler: the wizard runs the tool itself and calls report.
            return true;
        }

        try {
            $result = $handler($step, $package);
        } catch (\Throwable $e) {
            $this->repository->updateStep((int) $step['id'], [
                'status'         => 'failed',
                'result_summary' => ['message' => $e->getMessage()],
                'finished_at'    => current_time('mysql', true),
            ]);

            return $this->error('package_step_handler_failed', $e->getMessage(), 500);
        }

        if (is_wp_error($result)) {
            $this->repository->updateStep((int) $step['id'], [
                'status'         => 'failed',
                'result_summary' => ['message' => $result->get_error_message()],
                'finished_at'    => current_time('mysql', true),
            ]);

            return $result;
        }

        // A handler that returns an outcome settles the step now; null means
        // it started async work and the wizard reports completion later.
        // An unrecognised status fails CLOSED: a handler typo must not unblock
        // dependent steps.
        if (is_array($result) && isset($result['status'])) {
            $rawStatus = (string) $result['status'];
            $valid = in_array($rawStatus, ['completed', 'failed', 'skipped'], true);
            $this->repository->updateStep((int) $step['id'], [
                'status'         => $valid ? $rawStatus : 'failed',
                'result_summary' => is_array($result['summary'] ?? null)
                    ? $result['summary']
                    : ($valid ? null : ['message' => sprintf('Handler returned invalid status "%s".', $rawStatus)]),
                'finished_at'    => current_time('mysql', true),
            ]);
        }

        return true;
    }

    /**
     * Recompute and persist the package status from its steps.
     *
     * @param array<string,mixed>       $package
     * @param list<array<string,mixed>> $steps
     */
    private function syncPackageStatus(array $package, array $steps): string
    {
        $statuses = array_map(static fn (array $s): string => (string) $s['status'], $steps);

        if ($steps === []) {
            $computed = 'pending';
        } elseif (in_array('running', $statuses, true)) {
            $computed = 'in_progress';
        } elseif (in_array('failed', $statuses, true)) {
            // A failed step halts advance(), so later pending steps cannot run:
            // the package is failed until the operator retries or removes it.
            $computed = 'failed';
        } elseif (in_array('pending', $statuses, true)) {
            $computed = in_array('completed', $statuses, true) ? 'in_progress' : 'pending';
        } else {
            // Every step is completed or skipped.
            $computed = 'completed';
        }

        if ($computed !== (string) $package['status']) {
            $fields = ['status' => $computed];
            // Terminal states stamp finished_at; a reopen (retry, new step)
            // clears it so the package does not look finished while in progress.
            $fields['finished_at'] = in_array($computed, ['completed', 'failed'], true)
                ? current_time('mysql', true)
                : null;
            $this->repository->updatePackage((string) $package['package_id'], $fields);
        }

        return $computed;
    }

    /**
     * Add derived fields the wizard needs on every step: ready (deps done),
     * blocked_by (ids of unfinished deps), and the live progress for import
     * steps.
     *
     * @param list<array<string,mixed>> $steps
     *
     * @return list<array<string,mixed>>
     */
    private function shapeStepsForOutput(array $steps): array
    {
        $plugin = Plugin::get_instance();

        foreach ($steps as $index => $step) {
            $blockedBy = $this->blockingDependencies($steps, $step);
            $steps[$index]['blocked_by'] = $blockedBy;
            $steps[$index]['ready'] = $step['status'] === 'pending' && $blockedBy === [];

            $sessionId = (string) ($step['session_id'] ?? '');
            if (Flows::isPackageImportFlow($step['step_type']) && $sessionId !== '') {
                $steps[$index]['progress'] = $plugin->StagingTable()->getImportSummary($sessionId);
            } else {
                $steps[$index]['progress'] = null;
            }
        }

        return $steps;
    }

    /**
     * The step IDs that block $step: explicit depends_on plus type-level
     * dependencies, filtered to those not yet completed/skipped.
     *
     * @param list<array<string,mixed>> $steps
     * @param array<string,mixed>       $step
     *
     * @return list<int>
     */
    private function blockingDependencies(array $steps, array $step): array
    {
        $byId = [];
        foreach ($steps as $candidate) {
            $byId[(int) $candidate['id']] = $candidate;
        }

        $deps = array_map('intval', (array) $step['depends_on']);

        $typeDeps = apply_filters('wicket_import_package_type_dependencies', self::DEFAULT_TYPE_DEPENDENCIES);
        if (is_array($typeDeps)) {
            foreach ((array) ($typeDeps[$step['step_type']] ?? []) as $requiredType) {
                // A type never depends on itself: a same-type requirement would
                // block every pair of steps of that type forever.
                if ($requiredType === $step['step_type']) {
                    continue;
                }
                foreach ($steps as $candidate) {
                    if ((int) $candidate['id'] !== (int) $step['id'] && $candidate['step_type'] === $requiredType) {
                        $deps[] = (int) $candidate['id'];
                    }
                }
            }
        }

        $blocking = [];
        foreach (array_unique($deps) as $depId) {
            if (!isset($byId[$depId])) {
                continue; // a deleted step no longer blocks
            }
            if (!in_array($byId[$depId]['status'], ['completed', 'skipped'], true)) {
                $blocking[] = $depId;
            }
        }

        return $blocking;
    }

    /**
     * @param list<array<string,mixed>> $steps
     *
     * @return array<string,mixed>|null
     */
    private function findStep(array $steps, int $stepId): ?array
    {
        foreach ($steps as $step) {
            if ((int) $step['id'] === $stepId) {
                return $step;
            }
        }

        return null;
    }

    /**
     * Compact per-row outcome counts for an import step's result summary.
     *
     * @param array<string,int> $summary getImportSummary() shape.
     *
     * @return array<string,int>
     */
    private function importResultSummary(array $summary): array
    {
        return [
            'total'                    => array_sum($summary),
            'imported'                 => (int) ($summary['imported'] ?? 0),
            'updated'                  => (int) ($summary['updated'] ?? 0),
            'skipped'                  => (int) ($summary['skipped'] ?? 0)
                + (int) ($summary['skipped_active_membership'] ?? 0),
            'failed'                   => (int) ($summary['failed'] ?? 0),
            'needs_review'             => (int) ($summary['needs_review'] ?? 0),
            'email_conflict'           => (int) ($summary['email_conflict'] ?? 0),
        ];
    }

    private function log(string $message, array $context = []): void
    {
        try {
            Plugin::get_instance()->Logger()->info($message, $context);
        } catch (\Throwable $e) {
            // Logging must never fail a package action.
        }
    }

    private function error(string $code, string $message, int $status, array $extra = []): WP_Error
    {
        return new WP_Error($code, $message, array_merge(['status' => $status], $extra));
    }
}
