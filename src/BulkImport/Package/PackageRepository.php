<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Package;

/**
 * Storage for import packages and their steps.
 *
 * A package is the orchestration record: an ordered list of steps (imports of
 * different flows plus external tool steps) that together form one migration.
 * Each step either points at a staged import session (session_id/batch_id) or
 * carries only config for an external step the wizard runs itself.
 *
 * All timestamps are UTC (current_time('mysql', true)), matching the batches
 * table. JSON columns are decoded on read so callers never touch raw blobs.
 */
final class PackageRepository
{
    private string $packagesTable;
    private string $stepsTable;

    public function __construct()
    {
        global $wpdb;
        $this->packagesTable = $wpdb->prefix . 'wicket_import_packages';
        $this->stepsTable = $wpdb->prefix . 'wicket_import_package_steps';

        $this->ensureSchema();
    }

    /**
     * Self-heal the schema when the package tables have not been created yet.
     * checkSchemaVersion() normally runs on admin/CLI loads; a REST-only
     * request right after a deploy would otherwise hit missing tables.
     */
    private function ensureSchema(): void
    {
        // Outside WordPress (unit tests, plain CLI) the option API is absent;
        // skip the self-heal rather than fatal.
        if (!function_exists('get_option') || !function_exists('update_option')) {
            return;
        }

        if (get_option('wicket_import_db_version') === WICKET_IMPORT_DB_VERSION) {
            return;
        }

        if (class_exists(\WicketImporter\BulkImport\Database\DbInstaller::class)) {
            \WicketImporter\BulkImport\Database\DbInstaller::checkSchemaVersion();
        }
    }

    /**
     * True when the package steps table exists (false on an install that has
     * not run the DB migration yet).
     */
    private function stepsTableExists(): bool
    {
        global $wpdb;

        $like = method_exists($wpdb, 'esc_like') ? $wpdb->esc_like($this->stepsTable) : $this->stepsTable;

        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $like));
    }

    /**
     * Insert a package row and return it.
     *
     * @param array<string,mixed> $metadata Free-form wizard state (JSON-encoded).
     *
     * @return array<string,mixed>
     */
    public function createPackage(string $name, int $userId, array $metadata = []): array
    {
        global $wpdb;

        $packageId = wp_generate_uuid4();
        $wpdb->insert(
            $this->packagesTable,
            [
                'package_id'          => $packageId,
                'name'                => $name,
                'status'              => 'pending',
                'created_by_user_id'  => $userId,
                'metadata'            => $metadata === [] ? null : wp_json_encode($metadata),
                'created_at'          => current_time('mysql', true),
                'updated_at'          => current_time('mysql', true),
                // Where this package was created. See OriginStamp.
                'origin'              => wp_json_encode(OriginStamp::current()),
            ],
            ['%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s']
        );

        return $this->getPackage($packageId) ?? [];
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getPackage(string $packageId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->packagesTable} WHERE package_id = %s", $packageId),
            ARRAY_A
        );

        return is_array($row) ? $this->shapePackage($row) : null;
    }

    /**
     * Most recent packages first.
     *
     * @return list<array<string,mixed>>
     */
    public function listPackages(int $limit = 20): array
    {
        global $wpdb;

        $limit = max(1, min(100, $limit));
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$this->packagesTable} ORDER BY id DESC LIMIT %d", $limit),
            ARRAY_A
        );

        return is_array($rows) ? array_map([$this, 'shapePackage'], $rows) : [];
    }

    /**
     * Update a package row. Only whitelisted columns are written.
     *
     * @param array<string,mixed> $fields
     */
    public function updatePackage(string $packageId, array $fields): void
    {
        global $wpdb;

        $allowed = ['name', 'status', 'finished_at'];
        $data = [];
        $formats = [];

        foreach ($allowed as $column) {
            if (array_key_exists($column, $fields)) {
                $data[$column] = $fields[$column];
                $formats[] = '%s';
            }
        }
        if (array_key_exists('metadata', $fields)) {
            $data['metadata'] = $fields['metadata'] === null ? null : wp_json_encode($fields['metadata']);
            $formats[] = '%s';
        }
        if (array_key_exists('origin', $fields)) {
            $data['origin'] = wp_json_encode($fields['origin']);
            $formats[] = '%s';
        }
        if (array_key_exists('auto_advance', $fields)) {
            $data['auto_advance'] = $fields['auto_advance'] ? 1 : 0;
            $formats[] = '%d';
        }

        if ($data === []) {
            return;
        }

        $data['updated_at'] = current_time('mysql', true);
        $formats[] = '%s';

        $wpdb->update($this->packagesTable, $data, ['package_id' => $packageId], $formats, ['%s']);
    }

    /**
     * Delete a package and its steps (the staged sessions are NOT touched).
     */
    public function deletePackage(string $packageId): void
    {
        global $wpdb;

        $wpdb->delete($this->stepsTable, ['package_id' => $packageId], ['%s']);
        $wpdb->delete($this->packagesTable, ['package_id' => $packageId], ['%s']);
    }

    /**
     * Insert a step and return it.
     *
     * @param array<string,mixed> $data
     *
     * @return array<string,mixed>
     */
    public function addStep(string $packageId, array $data): array
    {
        global $wpdb;

        $position = $data['position'] ?? $this->nextPosition($packageId);

        $wpdb->insert(
            $this->stepsTable,
            [
                'package_id'     => $packageId,
                'step_type'      => (string) ($data['step_type'] ?? ''),
                'label'          => (string) ($data['label'] ?? ''),
                'position'       => (int) $position,
                'status'         => (string) ($data['status'] ?? 'pending'),
                'session_id'     => $data['session_id'] ?? null,
                'batch_id'       => $data['batch_id'] ?? null,
                'depends_on'     => wp_json_encode(array_values(array_map('intval', (array) ($data['depends_on'] ?? [])))),
                'config'         => ($data['config'] ?? []) === [] ? null : wp_json_encode($data['config']),
                'result_summary' => null,
                'created_at'     => current_time('mysql', true),
            ],
            ['%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        $stepId = (int) $wpdb->insert_id;

        return $this->getStep($packageId, $stepId) ?? [];
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getStep(string $packageId, int $stepId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->stepsTable} WHERE package_id = %s AND id = %d",
                $packageId,
                $stepId
            ),
            ARRAY_A
        );

        return is_array($row) ? $this->shapeStep($row) : null;
    }

    /**
     * Steps in run order.
     *
     * @return list<array<string,mixed>>
     */
    public function getSteps(string $packageId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->stepsTable} WHERE package_id = %s ORDER BY position ASC, id ASC",
                $packageId
            ),
            ARRAY_A
        );

        return is_array($rows) ? array_map([$this, 'shapeStep'], $rows) : [];
    }

    /**
     * Update a step row. Only whitelisted columns are written.
     *
     * @param array<string,mixed> $fields
     */
    public function updateStep(int $stepId, array $fields): void
    {
        global $wpdb;

        $allowed = ['label', 'position', 'status', 'session_id', 'batch_id', 'started_at', 'finished_at'];
        $data = [];
        $formats = [];

        foreach ($allowed as $column) {
            if (array_key_exists($column, $fields)) {
                $data[$column] = $fields[$column];
                $formats[] = in_array($column, ['position'], true) ? '%d' : '%s';
            }
        }
        foreach (['depends_on', 'config', 'result_summary'] as $jsonColumn) {
            if (array_key_exists($jsonColumn, $fields)) {
                $value = $fields[$jsonColumn];
                $data[$jsonColumn] = $value === null ? null : wp_json_encode($value);
                $formats[] = '%s';
            }
        }

        if ($data === []) {
            return;
        }

        $wpdb->update($this->stepsTable, $data, ['id' => $stepId], $formats, ['%d']);
    }

    /**
     * Remove one step from a package.
     */
    public function deleteStep(string $packageId, int $stepId): void
    {
        global $wpdb;

        $wpdb->delete($this->stepsTable, ['package_id' => $packageId, 'id' => $stepId], ['%s', '%d']);
    }

    /**
     * True when the package's halted flag is set. One indexed read of the metadata column.
     */
    public function isHalted(string $packageId): bool
    {
        global $wpdb;

        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT metadata FROM {$this->packagesTable} WHERE package_id = %s",
            $packageId
        ));
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) && !empty($decoded['halted']);
    }

    /**
     * Set or clear the halted flag. Read-modify-write on the metadata JSON, so the wizard's own
     * keys stay.
     */
    public function setHalted(string $packageId, bool $halted): void
    {
        $package = $this->getPackage($packageId);
        if ($package === null) {
            return;
        }

        $metadata = is_array($package['metadata'] ?? null) ? $package['metadata'] : [];
        if ($halted) {
            $metadata['halted'] = true;
        } else {
            unset($metadata['halted']);
        }
        $this->updatePackage($packageId, ['metadata' => $metadata === [] ? null : $metadata]);
    }

    /**
     * The package that owns a staged session through a step, or null when no package does.
     */
    public function getPackageIdForSession(string $sessionId): ?string
    {
        global $wpdb;

        $packageId = $wpdb->get_var($wpdb->prepare(
            "SELECT package_id FROM {$this->stepsTable} WHERE session_id = %s ORDER BY id DESC LIMIT 1",
            $sessionId
        ));

        return is_string($packageId) && $packageId !== '' ? $packageId : null;
    }

    /**
     * True when this session belongs to a package step that has not finished
     * (pending, running or failed-with-rows-to-retry). Used by the run, kick and
     * session-delete routes so a package-driven session is driven by the package
     * runner, never manually.
     */
    public function hasOpenStepForSession(string $sessionId): bool
    {
        global $wpdb;

        if (!$this->stepsTableExists()) {
            return false;
        }

        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->stepsTable} WHERE session_id = %s AND status IN ('pending','running','failed')",
                $sessionId
            )
        );

        return $count > 0;
    }

    /**
     * Next position value (max + 1) for a package's steps.
     */
    private function nextPosition(string $packageId): int
    {
        global $wpdb;

        $max = $wpdb->get_var(
            $wpdb->prepare("SELECT MAX(position) FROM {$this->stepsTable} WHERE package_id = %s", $packageId)
        );

        return $max === null ? 0 : ((int) $max) + 1;
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>
     */
    private function shapePackage(array $row): array
    {
        return [
            'package_id'          => (string) $row['package_id'],
            'name'                => (string) $row['name'],
            'status'              => (string) $row['status'],
            'created_by_user_id'  => (int) $row['created_by_user_id'],
            'metadata'            => $this->decodeJson($row['metadata'] ?? null),
            // Where the package was created (null before the stamp existed), and whether the
            // opt-in server-side driver advances it. Both are new keys; the others are unchanged.
            'origin'              => $this->decodeJson($row['origin'] ?? null),
            'auto_advance'        => (int) ($row['auto_advance'] ?? 0) === 1,
            'created_at'          => (string) $row['created_at'],
            'updated_at'          => $row['updated_at'] ?? null,
            'finished_at'         => $row['finished_at'] ?? null,
        ];
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>
     */
    private function shapeStep(array $row): array
    {
        return [
            'id'             => (int) $row['id'],
            'package_id'     => (string) $row['package_id'],
            'step_type'      => (string) $row['step_type'],
            'label'          => (string) $row['label'],
            'position'       => (int) $row['position'],
            'status'         => (string) $row['status'],
            'session_id'     => $row['session_id'] ?: null,
            'batch_id'       => $row['batch_id'] ?: null,
            'depends_on'     => array_values(array_map('intval', $this->decodeJson($row['depends_on'] ?? null) ?? [])),
            'config'         => $this->decodeJson($row['config'] ?? null),
            'result_summary' => $this->decodeJson($row['result_summary'] ?? null),
            'created_at'     => (string) $row['created_at'],
            'started_at'     => $row['started_at'] ?? null,
            'finished_at'    => $row['finished_at'] ?? null,
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function decodeJson(mixed $raw): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
