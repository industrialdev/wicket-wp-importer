<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Subscriptions;

/**
 * Optional per-flow pacing for the chunk engine.
 *
 * A RowProcessor that also implements ChunkProfile tells BatchProcessor how to
 * run its chunks: how many rows to claim, how long a chunk may spend on rows,
 * and how long to wait before the next chunk. A flow whose processor does not
 * implement this interface keeps the engine defaults (the wicket_import_chunk_size
 * filter, no time budget, no pause, and the chunk cap ceil(total / size) + 5).
 * The cheque and member flows implement nothing, so they are not affected.
 *
 * A membership flow calls a remote API (the MDP) that has rate limits. A small
 * chunk and a pause spread those calls over time.
 */
interface ChunkProfile
{
    /**
     * Rows to claim in one chunk. The engine uses at least 1.
     */
    public function chunkSize(): int;

    /**
     * Seconds a chunk may spend on rows. The engine checks the time after each
     * row, so a chunk always finishes at least one row. Rows that were claimed
     * and not reached go back to 'pending'. Keep this below the Action Scheduler
     * runner window (30 seconds).
     */
    public function timeBudgetSeconds(): int;

    /**
     * Minimum seconds between the end of one chunk and the start of the next.
     * The first chunk of a run has no pause. 0 means no pause.
     */
    public function pauseSeconds(): int;
}
