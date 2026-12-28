<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Flows;

use WicketImporter\BulkImport\ImportPipeline;
use WicketImporter\BulkImport\Subscriptions\RowProcessor;
use WicketImporter\BulkImport\Subscriptions\RowResult;

/**
 * The member-flow RowProcessor: runs the existing ImportPipeline per-row work
 * on the Action Scheduler chunk engine.
 *
 * Why this exists: ImportPipeline::runImport() drives the member flow inline
 * on the request thread, capped at WICKET_IMPORT_INLINE_MAX_ROWS (200). The
 * package runner and any large migration need the same member semantics
 * (conflict check -> MDP person resolve -> tier -> membership CPT) executed in
 * bounded Action Scheduler chunks. This adapter is that bridge: it reuses the
 * SAME checkRowConflict() + processRow() methods the inline loop calls, so
 * there is one implementation of the member pipeline, not two.
 */
final class MemberRowProcessor implements RowProcessor
{
    public function __construct(private readonly ImportPipeline $pipeline) {}

    public function process(array $row): RowResult
    {
        $sessionId = (string) ($row['session_id'] ?? '');

        // The inline flow runs runConflictCheck() session-wide before claiming.
        // In chunk mode each row carries its own pre-pass so a chunk needs no
        // whole-session pass and a large file never blocks one request on the
        // MDP round-trips.
        $check = $this->pipeline->checkRowConflict($row, $sessionId);

        if ($check['outcome'] === 'partial') {
            // checkRowConflict() already wrote the email_conflict status; the
            // returned result mirrors it so BatchProcessor's write is a no-op.
            return RowResult::withStatus(RowResult::STATUS_EMAIL_CONFLICT, $check['message']);
        }

        if ($check['outcome'] === 'exact' && !empty($check['uuid'])) {
            // processRow() reads mdp_uuid off the row to tell a merge (updated)
            // from a create (imported). The check just persisted the uuid, so
            // mirror it onto this row copy.
            $row['mdp_uuid'] = $check['uuid'];
        }

        return $this->pipeline->processRow($row, $sessionId);
    }
}
