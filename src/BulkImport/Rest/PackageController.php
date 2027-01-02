<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Rest;

use WicketImporter\BulkImport\Package\PackageRepository;
use WicketImporter\BulkImport\Package\PackageService;
use WicketImporter\Support\SecuresRequests;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * REST surface for import packages — the orchestration API the wizard builds on.
 *
 * A package groups several imports (bundles, organizations, members) plus
 * external steps (subscription hand-off, linking tool, ...) into one ordered
 * run with a single progress/history view.
 *
 * All routes live under wicket/v1 and require manage_options.
 *
 *   POST   /import/package                                    Create a package.
 *   GET    /import/packages                                   List packages (recent first).
 *   GET    /import/package/{id}                               Package with steps + progress.
 *   POST   /import/package/{id}                               Update name / metadata.
 *   DELETE /import/package/{id}                               Delete package + step rows (releases sessions).
 *   POST   /import/package/{id}/step                          Add a step (multipart CSV for import flows).
 *   DELETE /import/package/{id}/step/{step_id}                Remove a step.
 *   POST   /import/package/{id}/step/{step_id}/replace        Replace an import step's CSV (keeps ID/order).
 *   POST   /import/package/{id}/step/{step_id}/run            Run one step (dependency-checked).
 *   POST   /import/package/{id}/step/{step_id}/retry          Retry failed rows of a step.
 *   POST   /import/package/{id}/step/{step_id}/accept         Accept a step completed with failed rows.
 *   POST   /import/package/{id}/step/{step_id}/report         Report an external step's outcome.
 *   POST   /import/package/{id}/advance                       Start (or resume) the next step.
 *
 * Import steps are staged sessions run by the importer's Action Scheduler
 * chunk engine; their status and counts are derived from the engine on every
 * read. External steps are executed by a handler registered via
 * `wicket_import_package_step_handlers` or reported by the wizard.
 */
final class PackageController
{
    use SecuresRequests;

    private const PACKAGE_ID_PATTERN = '(?P<package_id>[0-9a-fA-F-]{36})';
    private const STEP_ID_PATTERN = '(?P<step_id>\d+)';

    private PackageService $service;

    public function __construct()
    {
        $this->service = new PackageService(new PackageRepository());
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        $namespace = WICKET_IMPORT_REST_NAMESPACE;
        $permission = [$this, 'restPermissionCheck'];
        $packageBase = '/import/package/' . self::PACKAGE_ID_PATTERN;

        register_rest_route($namespace, '/import/package', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handleCreate'],
            'permission_callback' => $permission,
        ]);

        register_rest_route($namespace, '/import/packages', [
            'methods'             => 'GET',
            'callback'            => [$this, 'handleList'],
            'permission_callback' => $permission,
        ]);

        register_rest_route($namespace, $packageBase, [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'handleGet'],
                'permission_callback' => $permission,
            ],
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'handleUpdate'],
                'permission_callback' => $permission,
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [$this, 'handleDelete'],
                'permission_callback' => $permission,
            ],
        ]);

        register_rest_route($namespace, $packageBase . '/step', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handleAddStep'],
            'permission_callback' => $permission,
        ]);

        register_rest_route($namespace, $packageBase . '/step/' . self::STEP_ID_PATTERN, [
            'methods'             => 'DELETE',
            'callback'            => [$this, 'handleDeleteStep'],
            'permission_callback' => $permission,
        ]);

        register_rest_route($namespace, $packageBase . '/step/' . self::STEP_ID_PATTERN . '/replace', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handleReplaceStep'],
            'permission_callback' => $permission,
        ]);

        register_rest_route($namespace, $packageBase . '/step/' . self::STEP_ID_PATTERN . '/run', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handleRunStep'],
            'permission_callback' => $permission,
        ]);

        register_rest_route($namespace, $packageBase . '/step/' . self::STEP_ID_PATTERN . '/retry', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handleRetryStep'],
            'permission_callback' => $permission,
        ]);

        register_rest_route($namespace, $packageBase . '/step/' . self::STEP_ID_PATTERN . '/accept', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handleAcceptStep'],
            'permission_callback' => $permission,
        ]);

        register_rest_route($namespace, $packageBase . '/step/' . self::STEP_ID_PATTERN . '/report', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handleReportStep'],
            'permission_callback' => $permission,
        ]);

        foreach (['halt' => 'handleHalt', 'resume' => 'handleResume', 'move-origin' => 'handleMoveOrigin'] as $path => $callback) {
            register_rest_route($namespace, $packageBase . '/' . $path, [
                'methods'             => 'POST',
                'callback'            => [$this, $callback],
                'permission_callback' => $permission,
            ]);
        }

        register_rest_route($namespace, $packageBase . '/advance', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handleAdvance'],
            'permission_callback' => $permission,
        ]);
    }

    /**
     * POST /import/package — create an empty package.
     *
     * Body (JSON): {name, metadata?, auto_advance?}.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleCreate(WP_REST_Request $request)
    {
        $params = $this->jsonParams($request);
        $name = $this->cleanText($params['name'] ?? '', 255);
        if ($name === '') {
            return $this->error('package_name_required', __('A package name is required.', 'wicket-wp-importer'), 400);
        }
        $metadata = is_array($params['metadata'] ?? null) ? $params['metadata'] : [];

        $package = $this->service->createPackage($name, $metadata);

        // The opt-in server-side driver is off unless the caller asks for it.
        if (!empty($package['package_id']) && array_key_exists('auto_advance', $params)) {
            $updated = $this->service->updatePackage((string) $package['package_id'], [
                'auto_advance' => filter_var($params['auto_advance'], FILTER_VALIDATE_BOOLEAN),
            ]);
            $package = is_array($updated) ? $updated : $package;
        }

        return new WP_REST_Response($package, 201);
    }

    /**
     * GET /import/packages — list packages (most recent first).
     *
     * @return WP_REST_Response
     */
    public function handleList(WP_REST_Request $request)
    {
        $limit = (int) ($request->get_param('limit') ?? 20);

        return new WP_REST_Response([
            'packages' => $this->service->listPackages($limit),
        ], 200);
    }

    /**
     * GET /import/package/{id} — package with steps, dependency flags and progress.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleGet(WP_REST_Request $request)
    {
        $package = $this->service->getPackage((string) $request['package_id']);
        if ($package === null) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        return new WP_REST_Response($package, 200);
    }

    /**
     * DELETE /import/package/{id} — delete the package and its step rows.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleDelete(WP_REST_Request $request)
    {
        $packageId = (string) $request['package_id'];
        $result = $this->service->deletePackage($packageId);
        if (is_wp_error($result)) {
            return $result;
        }
        if (!$result) {
            return $this->error('package_not_found', __('Import package not found.', 'wicket-wp-importer'), 404);
        }

        return new WP_REST_Response(['deleted' => true, 'package_id' => $packageId], 200);
    }

    /**
     * POST /import/package/{id} — update name and/or metadata (wizard state).
     *
     * Body (JSON): {name?, metadata?, auto_advance?}.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleUpdate(WP_REST_Request $request)
    {
        $params = array_merge($this->jsonParams($request), $request->get_params());
        $fields = [];
        if (array_key_exists('name', $params)) {
            $fields['name'] = $this->cleanText($params['name'], 255);
        }
        if (array_key_exists('metadata', $params)) {
            $fields['metadata'] = $this->decodeArrayParam($params['metadata']);
            if ($fields['metadata'] === null) {
                return $this->error('package_metadata_invalid', __('metadata must be an object.', 'wicket-wp-importer'), 400);
            }
        }
        if (array_key_exists('auto_advance', $params)) {
            $fields['auto_advance'] = filter_var($params['auto_advance'], FILTER_VALIDATE_BOOLEAN);
        }

        $result = $this->service->updatePackage((string) $request['package_id'], $fields);
        if (is_wp_error($result)) {
            return $result;
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * POST /import/package/{id}/step/{step_id}/replace — replace an import
     * step's CSV, keeping the step's ID, position and dependencies.
     *
     * Multipart: `file` (CSV).
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleReplaceStep(WP_REST_Request $request)
    {
        $result = $this->service->replaceStep((string) $request['package_id'], (int) $request['step_id'], $request);
        if (is_wp_error($result)) {
            return $result;
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * POST /import/package/{id}/step/{step_id}/retry — retry failed rows.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleRetryStep(WP_REST_Request $request)
    {
        $result = $this->service->retryStep((string) $request['package_id'], (int) $request['step_id']);
        if (is_wp_error($result)) {
            return $result;
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * POST /import/package/{id}/step/{step_id}/accept — accept a step completed
     * with failed rows so dependents can run.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleAcceptStep(WP_REST_Request $request)
    {
        $result = $this->service->acceptStep((string) $request['package_id'], (int) $request['step_id']);
        if (is_wp_error($result)) {
            return $result;
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * POST /import/package/{id}/step — add a step.
     *
     * Import flows (member | org | bundle): multipart with `file` (CSV) plus
     * optional `label`, `depends_on` (JSON array of step IDs), `config` (JSON).
     * External step types (subscription, link, ...): JSON or form fields only.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleAddStep(WP_REST_Request $request)
    {
        $packageId = (string) $request['package_id'];

        $params = array_merge(
            $this->jsonParams($request),
            $request->get_params()
        );

        $type = sanitize_key((string) ($params['type'] ?? ''));
        $dependsOn = $this->decodeListParam($params['depends_on'] ?? []);
        $config = $this->decodeArrayParam($params['config'] ?? []);

        $result = $this->service->addStep(
            $packageId,
            $type,
            [
                'label'      => $this->cleanText($params['label'] ?? '', 255),
                'depends_on' => $dependsOn,
                'config'     => $config,
            ],
            $request
        );

        if (is_wp_error($result)) {
            return $result;
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * DELETE /import/package/{id}/step/{step_id} — remove a step.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleDeleteStep(WP_REST_Request $request)
    {
        $result = $this->service->deleteStep((string) $request['package_id'], (int) $request['step_id']);
        if (is_wp_error($result)) {
            return $result;
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * POST /import/package/{id}/step/{step_id}/run — run one step.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleRunStep(WP_REST_Request $request)
    {
        $result = $this->service->runStep((string) $request['package_id'], (int) $request['step_id']);
        if (is_wp_error($result)) {
            return $result;
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * POST /import/package/{id}/step/{step_id}/report — report an external step.
     *
     * Body (JSON): {status: completed|failed|skipped, summary?: object}.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleReportStep(WP_REST_Request $request)
    {
        $params = array_merge($this->jsonParams($request), $request->get_params());
        $status = sanitize_key((string) ($params['status'] ?? ''));
        $summary = $this->decodeArrayParam($params['summary'] ?? null);

        $result = $this->service->reportStep(
            (string) $request['package_id'],
            (int) $request['step_id'],
            $status,
            $summary
        );
        if (is_wp_error($result)) {
            return $result;
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * POST /import/package/{id}/advance — start the next runnable step.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function handleAdvance(WP_REST_Request $request)
    {
        $result = $this->service->advance((string) $request['package_id']);
        if (is_wp_error($result)) {
            return $result;
        }

        return new WP_REST_Response($result, 200);
    }

    /**
     * POST /import/package/{id}/halt: stop the package at the next chunk boundary.
     */
    public function handleHalt(WP_REST_Request $request)
    {
        return $this->respond($this->service->halt((string) $request['package_id']));
    }

    /**
     * POST /import/package/{id}/resume: clear the halt and advance.
     */
    public function handleResume(WP_REST_Request $request)
    {
        return $this->respond($this->service->resume((string) $request['package_id']));
    }

    /**
     * POST /import/package/{id}/move-origin: accept this site as the package's new home.
     */
    public function handleMoveOrigin(WP_REST_Request $request)
    {
        return $this->respond($this->service->moveOrigin((string) $request['package_id']));
    }

    /**
     * @param array<string,mixed>|WP_Error $result
     */
    private function respond(array|WP_Error $result)
    {
        return is_wp_error($result) ? $result : new WP_REST_Response($result, 200);
    }

    /**
     * @return array<string,mixed>
     */
    private function jsonParams(WP_REST_Request $request): array
    {
        $params = $request->get_json_params();

        return is_array($params) ? $params : [];
    }

    /**
     * Sanitize a text field and bound its length to the column size.
     */
    private function cleanText(mixed $value, int $maxLength): string
    {
        $text = sanitize_text_field((string) $value);

        return mb_substr($text, 0, $maxLength);
    }

    /**
     * Accept a list either as an array or a JSON-encoded string (multipart form).
     *
     * @return list<int>
     */
    private function decodeListParam(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_map('intval', array_filter($value, 'is_numeric'))));
    }

    /**
     * Accept an object either as an array or a JSON-encoded string.
     *
     * @return array<string,mixed>|null
     */
    private function decodeArrayParam(mixed $value): ?array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : null;
        }

        return is_array($value) ? $value : null;
    }

    private function error(string $code, string $message, int $status, array $extra = []): WP_Error
    {
        return new WP_Error($code, $message, array_merge(['status' => $status], $extra));
    }
}
