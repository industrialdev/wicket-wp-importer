<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Package;

use WicketImporter\BulkImport\Flows;
use WicketImporter\BulkImport\Subscriptions\BatchProcessor;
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

        // A flow that cannot run on this site is not staged. The shipped flows implement no
        // availability check, so this never refuses them.
        $unavailable = Flows::isPackageImportFlow($type) ? Plugin::get_instance()->BatchProcessor()->availabilityBlock($type) : null;
        if ($unavailable !== null) {
            return $this->error('package_step_flow_unavailable', $unavailable, 409);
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
                ->stage($upload, $type, capAtInlineMax: false, bypassActiveSessionGate: true, acceptBundleLink: true);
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

        // Tell the engine which package owns the batch, and give it the step options.
        if ($batchId !== null) {
            Plugin::get_instance()->BatchProcessor()->setBatchOptions($batchId, ['package_id' => $packageId, 'defaults' => $config]);
        }

        $this->log('Import package step added.', [
            'package_id' => $packageId,
            'step_id'    => $step['id'] ?? 0,
            'step_type'  => $type,
            'session_id' => $sessionId,
        ]);

        $package = $this->getPackage($packageId) ?? $step;
        $package['created_step_id'] = (int) $step['id'];

        return $package;
    }

    /**
     * Reserve a streaming import step before any row is staged (the hold).
     *
     * A streaming ingest can run for minutes. If the step row were written after the
     * ingest, the session would be unprotected while it runs: the upload gate and the
     * 24-hour session expiry find a session only through an open step row. This method
     * creates the step row first, with the session ID that the ingest will use, so the
     * existing open-step lookup protects the session from the first row. The ingest
     * then creates the batch row with file_state 'uploading' and stages the rows.
     *
     * If the ingest cannot start, the caller removes the row with releaseStreamingStep().
     *
     * @param array<string,mixed> $params label, depends_on and config, as for addStep().
     *
     * @return array{step: array<string,mixed>, session_id: string}|WP_Error
     */
    public function reserveStreamingStep(string $packageId, string $type, array $params): array|WP_Error
    {
        if ($this->repository->getPackage($packageId) === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $type = trim($type);
        if (!Flows::isPackageImportFlow($type)) {
            return $this->error('package_step_invalid_type', sprintf('"%s" is not an import flow, so it has no file to stream.', $type), 400);
        }

        $label = trim((string) ($params['label'] ?? ''));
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

        $sessionId = wp_generate_uuid4();
        $step = $this->repository->addStep($packageId, [
            'step_type'  => $type,
            'label'      => $label !== '' ? $label : $type,
            'depends_on' => $dependsOn,
            'config'     => is_array($params['config'] ?? null) ? $params['config'] : [],
            'session_id' => $sessionId,
            'batch_id'   => null,
        ]);

        if ($step === [] || empty($step['id'])) {
            return $this->error('package_step_create_failed', __('The step could not be stored.', 'wicket-wp-importer'), 500);
        }

        return ['step' => $step, 'session_id' => $sessionId];
    }

    /**
     * Remove a step that reserveStreamingStep() created, when its ingest could not start.
     */
    public function releaseStreamingStep(string $packageId, int $stepId): void
    {
        $this->repository->deleteStep($packageId, $stepId);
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
        $package['driver'] = $this->driverState($package, $steps);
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
     * Update a package's name and/or metadata (wizard state).
     *
     * @param array<string,mixed> $fields name and/or metadata.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function updatePackage(string $packageId, array $fields): array|WP_Error
    {
        if ($this->repository->getPackage($packageId) === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $update = [];
        if (array_key_exists('name', $fields)) {
            $name = trim((string) $fields['name']);
            if ($name === '') {
                return $this->error('package_name_required', __('A package name is required.', 'wicket-wp-importer'), 400);
            }
            $update['name'] = $name;
        }
        if (array_key_exists('metadata', $fields)) {
            if (!is_array($fields['metadata'])) {
                return $this->error('package_metadata_invalid', __('metadata must be an object.', 'wicket-wp-importer'), 400);
            }
            $update['metadata'] = $fields['metadata'];
            // The wizard replaces its own keys. The halted flag belongs to Halt and Resume.
            unset($update['metadata']['halted']);
            $current = $this->repository->getPackage($packageId);
            if (!empty($current['metadata']['halted'])) {
                $update['metadata']['halted'] = true;
            }
            if ($update['metadata'] === []) {
                $update['metadata'] = null;
            }
        }
        if (array_key_exists('auto_advance', $fields)) {
            $update['auto_advance'] = (bool) $fields['auto_advance'];
        }

        if ($update !== []) {
            $this->repository->updatePackage($packageId, $update);
        }

        // The opt-in driver: switching it on queues a tick, so an idle package starts by itself.
        // Switching it off removes the queued tick.
        if (array_key_exists('auto_advance', $update)) {
            if ($update['auto_advance']) {
                PackageDriver::scheduleTick($packageId);
            } elseif (function_exists('as_unschedule_all_actions')) {
                \as_unschedule_all_actions(PackageDriver::TICK_HOOK, [$packageId]);
            }
        }

        return $this->getPackage($packageId) ?? [];
    }

    /**
     * Delete a package, its step rows, and release its staged sessions so they
     * do not keep blocking manual uploads. Refuses while any import step has a
     * run in flight.
     *
     * @return bool|WP_Error
     */
    public function deletePackage(string $packageId): bool|WP_Error
    {
        if ($this->repository->getPackage($packageId) === null) {
            return false;
        }

        $steps = $this->syncSteps($packageId);
        foreach ($steps as $step) {
            if ($this->stepInFlight($step)) {
                return $this->error(
                    'package_step_running',
                    __('An import step has a run in flight; wait for it to finish before deleting the package.', 'wicket-wp-importer'),
                    409
                );
            }
        }

        foreach ($steps as $step) {
            $this->releaseStepSession($step);
        }
        $this->repository->deletePackage($packageId);

        return true;
    }

    /**
     * True when an import step's chunk chain is queued or a worker holds rows.
     *
     * @param array<string,mixed> $step
     */
    private function stepInFlight(array $step): bool
    {
        if (!Flows::isPackageImportFlow($step['step_type'])) {
            return false;
        }
        $sessionId = (string) ($step['session_id'] ?? '');
        if ($sessionId === '') {
            return false;
        }
        $plugin = Plugin::get_instance();

        return $plugin->BatchProcessor()->hasPendingChunk($sessionId)
            || $plugin->StagingTable()->isSessionRunning($sessionId);
    }

    /**
     * Release a removed step's staged session: pending/processing rows expire
     * and a still-running batch row is marked cleared, so the session stops
     * blocking manual uploads and the TTL reaper.
     *
     * @param array<string,mixed> $step
     */
    private function releaseStepSession(array $step): void
    {
        if (!Flows::isPackageImportFlow($step['step_type'])) {
            return;
        }
        $sessionId = (string) ($step['session_id'] ?? '');
        if ($sessionId === '') {
            return;
        }

        global $wpdb;
        Plugin::get_instance()->StagingTable()->releaseSession($sessionId);
        $wpdb->update(
            $wpdb->prefix . 'wicket_import_batches',
            ['status' => 'cleared', 'finished_at' => current_time('mysql', true)],
            ['session_id' => $sessionId, 'status' => 'running'],
            ['%s', '%s'],
            ['%s', '%s']
        );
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
        $originBlock = $this->originBlock($package);
        if ($originBlock !== null) {
            return $originBlock;
        }
        $haltBlock = $this->haltBlock($package);
        if ($haltBlock !== null) {
            return $haltBlock;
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
        $originBlock = $this->originBlock($package);
        if ($originBlock !== null) {
            return $originBlock;
        }
        $haltBlock = $this->haltBlock($package);
        if ($haltBlock !== null) {
            return $haltBlock;
        }

        $steps = $this->syncSteps($packageId);

        foreach ($steps as $step) {
            if (in_array($step['status'], ['completed', 'skipped'], true)) {
                continue;
            }

            // A stalled running import step is resumed here (chain died after
            // a wp-cron miss): the first unfinished step still decides.
            if ($step['status'] === 'running'
                && Flows::isPackageImportFlow($step['step_type'])
                && $this->isImportStepResumable($step)) {
                $result = $this->startImportStep($step);
                if (is_wp_error($result)) {
                    return $result;
                }
                break;
            }

            // Otherwise: running, failed or completed_with_failures (waiting for
            // the operator to retry/accept/remove it) -> nothing starts.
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
        if ($this->stepInFlight($step)) {
            return $this->error(
                'package_step_running',
                __('This step has an import run in flight; wait for it to finish before deleting the step.', 'wicket-wp-importer'),
                409
            );
        }

        $this->repository->deleteStep($packageId, $stepId);
        // Release the staged session so it does not keep blocking manual uploads.
        $this->releaseStepSession($step);

        return $this->getPackage($packageId) ?? [];
    }

    /**
     * Retry a failed step.
     *
     * Import steps: reset the session's FAILED rows to pending (needs_review
     * and email_conflict are human decisions and stay put), re-open the batch
     * and re-arm the chunk chain. External steps: run the step again.
     *
     * @return array<string,mixed>|WP_Error The synced package.
     */
    public function retryStep(string $packageId, int $stepId): array|WP_Error
    {
        $package = $this->repository->getPackage($packageId);
        if ($package === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }
        $originBlock = $this->originBlock($package);
        if ($originBlock !== null) {
            return $originBlock;
        }
        $haltBlock = $this->haltBlock($package);
        if ($haltBlock !== null) {
            return $haltBlock;
        }

        $steps = $this->syncSteps($packageId);
        $step = $this->findStep($steps, $stepId);
        if ($step === null) {
            return $this->error('package_step_not_found', __('Import package step not found.', 'wicket-wp-importer'), 404);
        }

        if (!Flows::isPackageImportFlow($step['step_type'])) {
            if ($step['status'] !== 'failed') {
                return $this->error('package_step_not_retryable', __('Only a failed step can be retried.', 'wicket-wp-importer'), 409);
            }

            return $this->runStep($packageId, $stepId);
        }

        if (!in_array($step['status'], ['failed', 'completed_with_failures'], true)) {
            return $this->error('package_step_not_retryable', __('Only a failed step, or one completed with failed rows, can be retried.', 'wicket-wp-importer'), 409);
        }

        $sessionId = (string) ($step['session_id'] ?? '');
        if ($sessionId === '') {
            return $this->error('package_step_no_session', __('This import step has no staged session.', 'wicket-wp-importer'), 409);
        }

        $plugin = Plugin::get_instance();
        $batchProcessor = $plugin->BatchProcessor();
        $staging = $plugin->StagingTable();

        if ($batchProcessor->hasPendingChunk($sessionId) || $staging->isSessionRunning($sessionId)) {
            return $this->error('package_step_running', __('This step is already queued or running.', 'wicket-wp-importer'), 409);
        }

        // One package at a time on a site.
        $locked = $this->takeLock($packageId);
        if ($locked !== null) {
            return $locked;
        }

        $reset = $staging->resetFailedForRetry($sessionId);
        if ($reset === 0) {
            $this->settleLock($packageId);

            return $this->error('package_step_nothing_to_retry', __('This step has no failed rows to retry.', 'wicket-wp-importer'), 409);
        }

        if ($batchProcessor->reopenForRetry($sessionId) === null) {
            $this->settleLock($packageId);

            return $this->error('package_step_retry_unavailable', __('The batch for this step could not be re-opened for a retry.', 'wicket-wp-importer'), 409);
        }

        $batchId = $batchProcessor->startChainOnUploadBatch($sessionId);
        if ($batchId === null) {
            $batchProcessor->rollbackReopenedBatch($sessionId);
            $this->settleLock($packageId);

            return $this->error('package_step_retry_unavailable', __('The retry could not be scheduled; try again.', 'wicket-wp-importer'), 409);
        }

        $this->repository->updateStep($stepId, [
            'status'         => 'running',
            'batch_id'       => $batchId,
            'started_at'     => current_time('mysql', true),
            'finished_at'    => null,
            'result_summary' => null,
        ]);

        return $this->getPackage($packageId) ?? [];
    }

    /**
     * Accept a step that completed with failed rows: marks it completed so
     * dependent steps can run (the operator reviewed the failures).
     *
     * @return array<string,mixed>|WP_Error The synced package.
     */
    public function acceptStep(string $packageId, int $stepId): array|WP_Error
    {
        if ($this->repository->getPackage($packageId) === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $steps = $this->syncSteps($packageId);
        $step = $this->findStep($steps, $stepId);
        if ($step === null) {
            return $this->error('package_step_not_found', __('Import package step not found.', 'wicket-wp-importer'), 404);
        }
        if (!Flows::isPackageImportFlow($step['step_type']) || $step['status'] !== 'completed_with_failures') {
            return $this->error('package_step_not_acceptable', __('Only an import step completed with failed rows can be accepted.', 'wicket-wp-importer'), 409);
        }

        $this->repository->updateStep($stepId, [
            'status'      => 'completed',
            'finished_at' => current_time('mysql', true),
        ]);

        return $this->getPackage($packageId) ?? [];
    }

    /**
     * Replace an import step's CSV with a fresh upload, keeping the step's ID,
     * position, label, config and dependencies so ordering is preserved.
     * Refuses while the step has a run in flight.
     *
     * @return array<string,mixed>|WP_Error The synced package.
     */
    public function replaceStep(string $packageId, int $stepId, WP_REST_Request $upload): array|WP_Error
    {
        if ($this->repository->getPackage($packageId) === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $steps = $this->syncSteps($packageId);
        $step = $this->findStep($steps, $stepId);
        if ($step === null) {
            return $this->error('package_step_not_found', __('Import package step not found.', 'wicket-wp-importer'), 404);
        }
        if (!Flows::isPackageImportFlow($step['step_type'])) {
            return $this->error('package_step_not_import', __('Only an import step takes a file.', 'wicket-wp-importer'), 409);
        }
        if ($this->stepInFlight($step)) {
            return $this->error('package_step_running', __('This step has an import run in flight; wait for it to finish before replacing the file.', 'wicket-wp-importer'), 409);
        }

        $staged = (new UploadStager(Plugin::get_instance()->Logger()))
            ->stage($upload, $step['step_type'], capAtInlineMax: false, bypassActiveSessionGate: true, acceptBundleLink: true);
        if (is_wp_error($staged)) {
            return $staged;
        }

        $this->releaseStepSession($step);

        $this->repository->updateStep($stepId, [
            'session_id'     => (string) $staged['session_id'],
            'batch_id'       => (string) $staged['batch_id'],
            'status'         => 'pending',
            'started_at'     => null,
            'finished_at'    => null,
            'result_summary' => null,
        ]);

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
     * What the screen shows about the server-side driver: whether it is on, whether the package
     * was halted, and the step that stops the package. advance() starts no step after a step
     * that ended 'failed' or 'completed_with_failures', so that step is why a driven package
     * stands still.
     *
     * @param array<string,mixed>       $package A shaped package.
     * @param list<array<string,mixed>> $steps   Synced steps.
     *
     * @return array{mode: string, auto_advance: bool, halted: bool, stopped_by: array{step_id: int, status: string}|null}
     */
    private function driverState(array $package, array $steps): array
    {
        $stoppedBy = null;
        foreach ($steps as $step) {
            if (in_array($step['status'], ['failed', 'completed_with_failures'], true)) {
                $stoppedBy = ['step_id' => (int) $step['id'], 'status' => (string) $step['status']];
                break;
            }
        }

        $auto = !empty($package['auto_advance']);

        return [
            'mode'         => $auto ? 'auto' : 'manual',
            'auto_advance' => $auto,
            'halted'       => !empty($package['metadata']['halted']),
            'stopped_by'   => $stoppedBy,
        ];
    }

    /**
     * Take the site's package lock for a package, or refuse because another package holds it.
     * Returns null when the package holds the lock now, or when the lock is off.
     */
    private function takeLock(string $packageId): ?WP_Error
    {
        if (PackageLock::acquire($packageId)) {
            return null;
        }

        $holder = PackageLock::holder();
        $other = $holder !== null ? $this->repository->getPackage($holder['package_id']) : null;

        return $this->error(
            'package_locked',
            sprintf(
                /* translators: %s: the name of the package that is running. */
                __('Another import package ("%s") is running on this site. Wait until it finishes or halts, then try again.', 'wicket-wp-importer'),
                (string) ($other['name'] ?? __('unknown', 'wicket-wp-importer'))
            ),
            409
        );
    }

    /**
     * Release the package lock when no chain of the package is running and nothing will start
     * one by itself.
     *
     * The lock stays while an import step runs, and between steps of a driven package whose
     * next step is ready to start. It is released when the package is idle, done, failed,
     * halted, or waits for an operator's Accept. Another package may then start. After the
     * Accept, the package takes the lock again when its next step starts.
     */
    public function settleLock(string $packageId): void
    {
        if (!PackageLock::enabled()) {
            return;
        }

        $package = $this->repository->getPackage($packageId);
        if ($package === null) {
            PackageLock::release($packageId);

            return;
        }

        // A halted package runs no chain, so it holds no lock.
        if (!empty($package['metadata']['halted'])) {
            PackageLock::release($packageId);

            return;
        }

        $steps = $this->syncSteps($packageId);
        foreach ($steps as $step) {
            if ($step['status'] === 'running' && Flows::isPackageImportFlow($step['step_type'])) {
                return;
            }
        }

        $driven = !empty($package['auto_advance']) && empty($package['metadata']['halted']);
        if ($driven && $this->nextRunnableImportStep($steps) !== null) {
            return;
        }

        PackageLock::release($packageId);
    }

    /**
     * The step that advance() would start next, when it is an import step and nothing blocks it.
     *
     * @param list<array<string,mixed>> $steps
     *
     * @return array<string,mixed>|null
     */
    private function nextRunnableImportStep(array $steps): ?array
    {
        foreach ($steps as $step) {
            if (in_array($step['status'], ['completed', 'skipped'], true)) {
                continue;
            }

            // The first unfinished step decides, as in advance().
            $runnable = $step['status'] === 'pending'
                && Flows::isPackageImportFlow($step['step_type'])
                && $this->blockingDependencies($steps, $step) === [];

            return $runnable ? $step : null;
        }

        return null;
    }

    /**
     * Halt a package: stop it at the next chunk boundary.
     *
     * The flag goes first, so a chunk that starts from now on stops at once. Then the queued
     * chunk actions of the package's steps and its queued tick are cancelled one by one, each
     * with its exact arguments (never a cancel-all with empty arguments, which would cancel the
     * chunks of other flows). A chunk that runs now finishes its rows. Halt works on a package of
     * another site and while another package holds the lock: it writes only the flag and removes
     * queued actions of this package.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function halt(string $packageId): array|WP_Error
    {
        $package = $this->repository->getPackage($packageId);
        if ($package === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $this->repository->setHalted($packageId, true);

        if (function_exists('as_get_scheduled_actions') && function_exists('as_unschedule_action')) {
            $sessions = [];
            foreach ($this->repository->getSteps($packageId) as $step) {
                if (!empty($step['session_id'])) {
                    $sessions[(string) $step['session_id']] = true;
                }
            }
            $queued = \as_get_scheduled_actions([
                'hook'     => 'wicket_import_process_chunk',
                'status'   => \ActionScheduler_Store::STATUS_PENDING,
                'per_page' => -1,
            ]);
            foreach ($queued as $action) {
                $args = (array) $action->get_args();
                if (isset($args[1], $sessions[(string) $args[1]])) {
                    \as_unschedule_action('wicket_import_process_chunk', $args);
                }
            }
            \as_unschedule_action(PackageDriver::TICK_HOOK, [$packageId]);
        }

        PackageLock::release($packageId);

        return $this->getPackage($packageId) ?? $package;
    }

    /**
     * Resume a halted package: clear the flag, then advance. A step that stalled under the halt
     * restarts through the same stalled-step rule as advance(). A driven package gets a tick.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function resume(string $packageId): array|WP_Error
    {
        $package = $this->repository->getPackage($packageId);
        if ($package === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }
        $originBlock = $this->originBlock($package);
        if ($originBlock !== null) {
            return $originBlock;
        }
        if (empty($package['metadata']['halted'])) {
            return $this->error('package_not_halted', __('This package is not halted.', 'wicket-wp-importer'), 409);
        }

        $this->repository->setHalted($packageId, false);
        $result = $this->advance($packageId);
        if (is_wp_error($result)) {
            // The package stays resumed but did not start: put the flag back so the state is clear.
            $this->repository->setHalted($packageId, true);

            return $result;
        }
        if (!empty($package['auto_advance'])) {
            PackageDriver::scheduleTick($packageId);
        }

        return $result;
    }

    /**
     * Accept that this site is the new home of a package created on another site (a moved or
     * cloned site). Stamps the package with this site's origin and clears only this package's own
     * lock. Another package's lock stays.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function moveOrigin(string $packageId): array|WP_Error
    {
        $package = $this->repository->getPackage($packageId);
        if ($package === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        $this->repository->updatePackage($packageId, ['origin' => OriginStamp::current()]);
        PackageLock::release($packageId);

        return $this->getPackage($packageId) ?? $package;
    }

    /**
     * Refuse a run, advance or retry on a halted package. Resume is the way back.
     *
     * @param array<string,mixed> $package A shaped package.
     */
    private function haltBlock(array $package): ?WP_Error
    {
        if (empty($package['metadata']['halted'])) {
            return null;
        }

        return $this->error('package_halted', __('This package is halted. Resume it first.', 'wicket-wp-importer'), 409);
    }

    /**
     * Refuse an action on a package that was created on another site.
     *
     * A database copied from production to staging carries its packages. Resuming one there
     * could write to the live MDP, which cannot be undone, so the action ends before any
     * write. Returns null when the package belongs to this site, when the check is off
     * (constant WICKET_IMPORT_ORIGIN_CHECK set to false) or when the package has no stamp.
     *
     * @param array<string,mixed> $package A shaped package.
     */
    private function originBlock(array $package): ?WP_Error
    {
        if (!OriginStamp::enabled()) {
            return null;
        }

        $stored = is_array($package['origin'] ?? null) ? $package['origin'] : null;
        $different = OriginStamp::differences($stored);
        if ($different === []) {
            return null;
        }

        return $this->error(
            'package_origin_mismatch',
            sprintf(
                /* translators: %s: comma-separated list of what differs, for example "site_url, db_hash". */
                __('This package was created on another site (%s differs). It does not run here. Use "Move to this site" only if you moved this site on purpose.', 'wicket-wp-importer'),
                implode(', ', $different)
            ),
            409
        );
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
        if (in_array($step['status'], ['completed', 'failed', 'skipped', 'completed_with_failures'], true)) {
            return $step;
        }

        $plugin = Plugin::get_instance();
        $batch = $plugin->BatchProcessor()->getBatchBySession($sessionId);
        $summary = $plugin->StagingTable()->getImportSummary($sessionId);
        $invalid = (int) ($plugin->StagingTable()->getValidationSummary($sessionId)['invalid'] ?? 0);
        // A streaming session (file_state set) also reports the rows that validation
        // skipped, so the step status can count them as unsuccessful. Every other
        // session passes null and keeps the rule of release 1.0.76.
        $streaming = ($batch['file_state'] ?? null) !== null && ($batch['file_state'] ?? '') !== '';
        $validationSkipped = static fn (): ?int => $streaming
            ? array_sum($plugin->StagingTable()->countValidationSkips($sessionId))
            : null;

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
            $summaryOut = $this->importResultSummary($summary, $invalid, $validationSkipped());
            $newStatus = 'failed';
        } elseif (in_array($batchStatus, ['completed', 'pending_review'], true)) {
            $summaryOut = $this->importResultSummary($summary, $invalid, $validationSkipped());
            $newStatus = $this->statusForFinishedRun($summaryOut);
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
                $summaryOut = $this->importResultSummary($summary, $invalid, $validationSkipped());
                $newStatus = $this->statusForFinishedRun($summaryOut);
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
            if (in_array($newStatus, ['completed', 'completed_with_failures', 'failed'], true)) {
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
        // One package at a time on a site: take the lock before the step starts. If the start
        // is refused for another reason, release it again when no chain runs.
        $packageId = (string) ($step['package_id'] ?? '');
        $locked = $this->takeLock($packageId);
        if ($locked !== null) {
            return $locked;
        }

        $result = $this->beginImportStep($step);
        if (is_wp_error($result)) {
            $this->settleLock($packageId);
        }

        return $result;
    }

    /**
     * The body of startImportStep(), after the package lock is taken.
     *
     * @param array<string,mixed> $step
     */
    private function beginImportStep(array $step): true|WP_Error
    {
        $sessionId = (string) ($step['session_id'] ?? '');
        if ($sessionId === '') {
            return $this->error('package_step_no_session', __('This import step has no staged session.', 'wicket-wp-importer'), 409);
        }

        $plugin = Plugin::get_instance();
        $batchProcessor = $plugin->BatchProcessor();

        // A flow that cannot run on this site does not start. The shipped flows implement no
        // availability check, so this never refuses them.
        $unavailable = $batchProcessor->availabilityBlock((string) ($step['step_type'] ?? ''));
        if ($unavailable !== null) {
            return $this->error('package_step_flow_unavailable', $unavailable, 409);
        }

        // File-ready guard: a streaming step cannot start while its file is still being
        // read. A step without file_state (every shipped step) is never refused.
        $block = $batchProcessor->fileBlockForSession($sessionId, (string) ($step['step_type'] ?? ''));
        if ($block === BatchProcessor::FILE_NOT_READY) {
            return $this->error('package_step_file_not_ready', __('The file of this step is still being read. Wait until it is ready, then run the step.', 'wicket-wp-importer'), 409);
        }
        if ($block === BatchProcessor::FILE_STATE_UNREADABLE) {
            return $this->error('package_step_file_state_unreadable', __('The state of this step\'s file could not be read. Try again.', 'wicket-wp-importer'), 409);
        }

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

        // A step added before the options existed, or reserved for a streaming ingest, gets its
        // package marker when it starts. The step options stay as they are.
        $batchProcessor->setBatchOptions($batchId, ['package_id' => (string) ($step['package_id'] ?? '')]);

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
        } elseif (in_array('failed', $statuses, true) || in_array('completed_with_failures', $statuses, true)) {
            // A failed (or failed-rows) step halts advance(), so later pending
            // steps cannot run: the package is failed until the operator
            // retries, accepts or removes the step.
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

            $isImport = Flows::isPackageImportFlow($step['step_type']);
            $steps[$index]['resumable'] = $isImport
                && $step['status'] === 'running'
                && $this->isImportStepResumable($step);

            $sessionId = (string) ($step['session_id'] ?? '');
            if ($isImport && $sessionId !== '') {
                $progress = $plugin->StagingTable()->getImportSummary($sessionId);
                $progress['pending_importable'] = $plugin->StagingTable()->countImportableInSession($sessionId);
                $progress['invalid'] = (int) ($plugin->StagingTable()->getValidationSummary($sessionId)['invalid'] ?? 0);
                $steps[$index]['progress'] = $progress;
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
     * Step status for a finished run: nothing succeeded -> failed; something
     * succeeded but rows failed/review-pending -> completed_with_failures (a
     * separate state that still blocks dependents until retried or accepted);
     * otherwise completed.
     *
     * @param array<string,int> $summary importResultSummary() shape.
     */
    private function statusForFinishedRun(array $summary): string
    {
        // A streaming session reports the rows that validation skipped. They are
        // 'skipped' rows, but the import never ran for them, so they are unsuccessful.
        // A session without the key (every legacy session) keeps the 1.0.76 rule.
        $validationSkipped = (int) ($summary['validation_skipped'] ?? 0);
        $succeeded = $summary['imported'] + $summary['updated'] + $summary['skipped'] - $validationSkipped;
        $unsuccessful = $summary['failed'] + $summary['needs_review'] + $summary['email_conflict'] + $validationSkipped;

        if ($succeeded === 0) {
            return 'failed';
        }

        return $unsuccessful > 0 ? 'completed_with_failures' : 'completed';
    }

    /**
     * Compact per-row outcome counts for an import step's result summary.
     *
     * @param array<string,int> $summary getImportSummary() shape.
     * @param int               $invalid Rows flagged invalid at validation (stay pending).
     *
     * @return array<string,int>
     */
    private function importResultSummary(array $summary, int $invalid = 0, ?int $validationSkipped = null): array
    {
        $result = [
            'total'                    => array_sum($summary),
            'imported'                 => (int) ($summary['imported'] ?? 0),
            'updated'                  => (int) ($summary['updated'] ?? 0),
            'skipped'                  => (int) ($summary['skipped'] ?? 0)
                + (int) ($summary['skipped_active_membership'] ?? 0),
            'failed'                   => (int) ($summary['failed'] ?? 0),
            'needs_review'             => (int) ($summary['needs_review'] ?? 0),
            'email_conflict'           => (int) ($summary['email_conflict'] ?? 0),
            'pending'                  => (int) ($summary['pending'] ?? 0),
            'invalid'                  => $invalid,
        ];

        // Only a streaming session adds the key, so a legacy step keeps its stored shape.
        if ($validationSkipped !== null) {
            $result['validation_skipped'] = $validationSkipped;
        }

        return $result;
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
