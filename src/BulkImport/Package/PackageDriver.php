<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Package;

/**
 * The opt-in server-side driver.
 *
 * Without it, the browser calls PackageService::advance() after each step, so a closed tab
 * stalls a long run. A package with auto_advance on is advanced by this driver instead. An
 * Action Scheduler action (TICK_HOOK, argument: the package ID) runs when a step's batch
 * finishes. The tick reads auto_advance each time it runs, then calls advance(), which picks
 * the next runnable step. The front-end advance call stays supported and can run beside it.
 *
 * advance() starts no step after a step that ended 'failed' or 'completed_with_failures', so
 * the driver halts there. One bad row ends a step 'completed_with_failures'. The operator
 * decides: Accept releases the next step, Retry runs the failed rows again.
 *
 * A lost tick shows as a stalled step; Resume restarts the package. A sweep that restarts a
 * lost tick by itself is a future feature.
 */
final class PackageDriver
{
    public const TICK_HOOK = 'wicket_import_package_tick';

    public function __construct(
        private readonly PackageService $service,
        private readonly PackageRepository $repository,
    ) {}

    /**
     * Queue a tick for a package. One tick at a time: a tick that is already queued for the
     * package is enough.
     */
    public static function scheduleTick(string $packageId, int $delaySeconds = 0): bool
    {
        if (!function_exists('as_schedule_single_action')) {
            return false;
        }
        if (function_exists('as_has_scheduled_action') && \as_has_scheduled_action(self::TICK_HOOK, [$packageId])) {
            return true;
        }

        return \as_schedule_single_action(time() + max(0, $delaySeconds), self::TICK_HOOK, [$packageId]) !== 0;
    }

    /**
     * Advance a driven package by one step. The callback of TICK_HOOK.
     */
    public function tick(string $packageId): void
    {
        $package = $this->repository->getPackage($packageId);
        if ($package === null || empty($package['auto_advance'])) {
            return;
        }
        if (!empty($package['metadata']['halted'])) {
            return;
        }

        // advance() refuses a package of another site and a site whose lock another package
        // holds. The driver never resumes such a package.
        $this->service->advance($packageId);
        $this->service->settleLock($packageId);
    }

    /**
     * React to a finished batch. The callback of the action wicket_import_batch_finished.
     *
     * A batch that no package step owns (cheque, member, a direct upload) is ignored. For a
     * package step, the lock is released when no chain is running and the package has no
     * next step to start by itself, and a driven package gets its next tick.
     */
    public function onBatchFinished(string $batchId, string $sessionId, string $status): void
    {
        $packageId = $this->repository->getPackageIdForSession($sessionId);
        if ($packageId === null) {
            return;
        }

        $this->service->settleLock($packageId);

        $package = $this->repository->getPackage($packageId);
        if ($package !== null && !empty($package['auto_advance']) && empty($package['metadata']['halted'])) {
            self::scheduleTick($packageId);
        }
    }
}
