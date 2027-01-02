<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Subscriptions;

/**
 * Optional check that a flow can run on this site.
 *
 * A RowProcessor or a registered Flow that implements this interface says when it
 * cannot run, for example because a class or method of another plugin is missing.
 * The engine then refuses to stage or start the flow, and ends a batch that is
 * already running as 'failed' with its rows left 'pending', so the run can start
 * again once the plugin is fixed. A processor that implements this interface also
 * stops the batch on a PHP \Error (such as a missing method) instead of failing
 * every row.
 *
 * The cheque and member flows implement nothing, so they are not affected.
 */
interface ChecksAvailability
{
    /**
     * True when the flow can run.
     */
    public function isAvailable(): bool;

    /**
     * A sentence that names the missing part. The engine shows it when isAvailable()
     * returns false.
     */
    public function unavailableMessage(): string;
}
