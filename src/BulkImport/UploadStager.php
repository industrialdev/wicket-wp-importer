<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport;

use WicketImporter\Services\Logger;
use WicketImporter\Support\ColumnOrder;
use WicketImporter\Support\CsvStorage;
use WicketImporter\Support\DefaultColumns;
use WicketImporter\ValueObjects\ColumnDefinition;
use WicketImporter\ValueObjects\ParseResult;
use WicketImporter\ValueObjects\ValidationResult;
use WicketImporter\ValueObjects\ValidationSummary;
use WicketImporter\WicketImporter as Plugin;
use WP_Error;
use WP_REST_Request;

/**
 * Stages a CSV upload into a session for any flow.
 *
 * Owns the whole upload path shared by every upload route and the package
 * runner: active-session gate, file reception (extension check, size check,
 * wp_handle_upload), parse, validate, stage, batch row, and CSV retention.
 * Extracted from UploadController so a package step can stage a file without
 * going through HTTP.
 *
 * Column contract comes from ColumnOrder::flowColumns($flow) — the single
 * resolution point every surface reads.
 */
final class UploadStager
{
    public function __construct(private readonly ?Logger $logger = null) {}

    /**
     * Receive, validate and stage a CSV upload for one flow.
     *
     * @param WP_REST_Request $request The upload request (file param `file`).
     * @param string          $flow    One of Flows::all().
     * @param bool            $capAtInlineMax Reject files over
     *                                   WICKET_IMPORT_INLINE_MAX_ROWS (the inline
     *                                   member path only; chunked flows have no cap).
     * @param bool            $bypassActiveSessionGate Package steps stage several
     *                                   sessions up front; the package runner
     *                                   serializes their execution, so the
     *                                   one-active-session upload gate does not apply.
     *
     * @return array{session_id:string,total_rows:int,valid_count:int,flagged_count:int,duplicate_count:int,batch_id:string}|WP_Error
     */
    public function stage(
        WP_REST_Request $request,
        string $flow,
        bool $capAtInlineMax,
        bool $bypassActiveSessionGate = false,
        bool $acceptBundleLink = false
    ): array|WP_Error {
        $plugin = Plugin::get_instance();
        $columns = ColumnOrder::flowColumns($flow);
        if ($acceptBundleLink && $flow === Flows::MEMBER) {
            // Optional bundle-link header, accepted ONLY on the chunked
            // flow upload and package steps (the legacy /import/upload keeps
            // its original contract and ignores an unknown header). It is
            // added at parse time without changing the member template/export
            // column set. Skip when an extension already declared the column.
            $hasBundleColumn = false;
            foreach ($columns as $column) {
                if ($column->key === 'membership_bundle_uuid') {
                    $hasBundleColumn = true;
                    break;
                }
            }
            if (!$hasBundleColumn) {
                $columns[] = DefaultColumns::memberBundleLink();
            }
        }

        // Concurrency gate: reject with 409 until the prior session is cleared
        // (DELETE /session/{id}) or finishes. Package steps opt out because the
        // package runner is what serializes them.
        if (!$bypassActiveSessionGate) {
            $activeSession = $plugin->StagingTable()->hasActiveSession();
            if ($activeSession !== null) {
                return $this->error(
                    'import_session_active',
                    __('An import session is already in progress. Clear or complete it before starting a new upload.', 'wicket-wp-importer'),
                    409,
                    ['blocking_session_id' => $activeSession]
                );
            }
        }

        [$error, $parse, $path, $originalName] = $this->receiveCsv($request, $columns);
        if ($error !== null) {
            return $error;
        }

        $sessionId = '';

        try {
            // B18: reject an oversized file at UPLOAD, not at /run. Without this
            // a large CSV stages fully then /run returns 413 forever, and the
            // staged 'pending' rows keep hasActiveSession() true so every later
            // upload is rejected with 409 until someone finds the DELETE endpoint.
            // Inline/member path only: chunked flows are built for scale.
            if ($capAtInlineMax && count($parse->rows) > WICKET_IMPORT_INLINE_MAX_ROWS) {
                return $this->error(
                    'import_too_many_rows',
                    sprintf(
                        __('This file has %1$d rows; the importer accepts up to %2$d per batch. Split the file and upload again.', 'wicket-wp-importer'),
                        count($parse->rows),
                        WICKET_IMPORT_INLINE_MAX_ROWS
                    ),
                    413
                );
            }

            $summary = $plugin->Validation()->validateBatch($parse->rows, $columns);

            $sessionId = wp_generate_uuid4();
            $plugin->StagingTable()->insertBatch(
                $this->buildStagedRows($parse->rows, $summary),
                $sessionId
            );

            // Record the run in the batches table so the Import History tab
            // lists the session and the run routes can read its flow. The
            // upload row is the only batch row for the session (WWID-2440).
            $batchId = $plugin->BatchProcessor()->startRun(
                $sessionId,
                $originalName,
                get_current_user_id(),
                $summary->total,
                $flow
            );

            return [
                'session_id'      => $sessionId,
                'total_rows'      => $summary->total,
                'valid_count'     => $summary->validCount,
                'flagged_count'   => count($summary->flagged),
                'duplicate_count' => count($summary->duplicates),
                'batch_id'        => $batchId,
            ];
        } finally {
            // Retain the original CSV: the staged rows cannot reconstruct it
            // (a flow spec ignores extra columns), so move it to durable,
            // download-only storage keyed by session. A failed move is non-fatal.
            if ($sessionId !== '' && $path !== '' && is_string($path) && file_exists($path) && !CsvStorage::store($path, $sessionId)) {
                $plugin->Logger()->warning('Failed to retain the uploaded CSV for the session.', [
                    'path' => $path,
                    'session_id' => $sessionId,
                ]);
            }
        }
    }

    /**
     * Shared file reception for CSV uploads: file param checks, PHP upload
     * errors, extension gate (S1), wp_handle_upload, and parse. One security
     * surface for every upload route (member, cheque, org, bundle).
     *
     * @param list<ColumnDefinition> $columns
     *
     * @return array{0: WP_Error|null, 1: ParseResult|null, 2: string, 3: string}
     *         [error, parsed result, moved file path, original filename].
     *         Exactly one of the first two is non-null.
     */
    private function receiveCsv(WP_REST_Request $request, array $columns): array
    {
        $file = $request->get_file_params()['file'] ?? null;

        if (!is_array($file) || !isset($file['error'])) {
            return [$this->error('import_no_file', __('No CSV file uploaded.', 'wicket-wp-importer'), 400), null, '', ''];
        }

        // PHP-level upload errors: size overruns -> 413, everything else -> 400.
        if ($file['error'] !== UPLOAD_ERR_OK) {
            if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                return [$this->error('import_too_large', __('The uploaded file exceeds the maximum size.', 'wicket-wp-importer'), 413), null, '', ''];
            }

            return [$this->error('import_upload_failed', __('The upload failed.', 'wicket-wp-importer'), 400), null, '', ''];
        }

        // S1: gate the extension on the SUBMITTED name BEFORE wp_handle_upload
        // moves the file into the web-accessible uploads dir. test_type stays
        // false (CSV has no magic bytes: finfo returns text/plain, so WP's mime
        // map would reject valid CSVs) — the extension is the only reliable
        // signal, so check it before the file lands on disk, not after.
        $originalName = (string) ($file['name'] ?? '');
        if (strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION)) !== 'csv') {
            return [$this->error('import_bad_type', __('Only .csv files are accepted.', 'wicket-wp-importer'), 415), null, '', ''];
        }

        // wp_handle_upload lives in wp-admin/includes/file.php (not always loaded in REST).
        if (!function_exists('wp_handle_upload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $upload = wp_handle_upload($file, [
            'test_form' => false,
            'test_type' => false,
        ]);

        if (isset($upload['error'])) {
            return [$this->error('import_upload_failed', $upload['error'], 400), null, '', ''];
        }

        $path = (string) ($upload['file'] ?? '');

        $parse = Plugin::get_instance()->FileParser()->parseFile($path, $columns, $request->get_param('delimiter'));
        if ($parse->hasError()) {
            $error = $this->error(
                $parse->hasSizeError() ? 'import_too_large' : 'import_parse_failed',
                $parse->error ?? __('CSV parse failed.', 'wicket-wp-importer'),
                $parse->hasSizeError() ? 413 : 400,
                ['missing_headers' => $parse->missingHeaders]
            );

            return [$error, null, $path, $originalName];
        }

        return [null, $parse, $path, $originalName];
    }

    /**
     * Map parsed rows + their validation results into staging-table row arrays.
     *
     * The authoritative per-row state lives in ValidationSummary::$results
     * (per the Task 5 audit), not in the derived $flagged/$duplicates buckets.
     *
     * @param list<\WicketImporter\ValueObjects\CsvRow> $rows
     */
    private function buildStagedRows(array $rows, ValidationSummary $summary): array
    {
        $staged = [];

        foreach ($rows as $csvRow) {
            $result = $summary->resultFor($csvRow->rowIndex);

            $staged[] = [
                'row_index'           => $csvRow->rowIndex,
                'raw_data'            => $csvRow->data,
                'validation_status'   => $result?->status ?? ValidationResult::STATUS_VALID,
                'validation_message'  => $result?->message,
                'flagged_fields'      => $result?->flaggedFields ?? [],
                'import_status'       => 'pending',
            ];
        }

        return $staged;
    }

    /**
     * Build a WP_Error carrying the REST status, matching the controller's
     * error contract (data['status']).
     */
    private function error(string $code, string $message, int $status, array $extra = []): WP_Error
    {
        return new WP_Error($code, $message, array_merge(['status' => $status], $extra));
    }
}
