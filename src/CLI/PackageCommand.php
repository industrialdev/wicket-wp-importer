<?php

declare(strict_types=1);

namespace WicketImporter\CLI;

use WicketImporter\BulkImport\Package\PackageRepository;
use WicketImporter\BulkImport\Package\PackageService;

/**
 * Stop or restart an import package from WP-CLI.
 *
 * Halt is the emergency stop. It works when the screen does not, and it needs no browser.
 */
final class PackageCommand
{
    /**
     * Halt a package at the next chunk boundary and cancel its queued work.
     *
     * A chunk that runs now finishes its rows. Nothing new starts until Resume.
     *
     * ## OPTIONS
     *
     * <package_id>
     * : The package UUID.
     *
     * ## EXAMPLES
     *
     *     wp wicket-import package halt 3f2b8c1e-0000-4000-8000-000000000000
     *
     * @param list<string> $args
     */
    public function halt(array $args): void
    {
        $result = (new PackageService(new PackageRepository()))->halt((string) ($args[0] ?? ''));
        if (is_wp_error($result)) {
            \WP_CLI::error($result->get_error_message());
        }

        \WP_CLI::success(sprintf('Halted package "%s".', (string) ($result['name'] ?? '')));
    }

    /**
     * Resume a halted package.
     *
     * ## OPTIONS
     *
     * <package_id>
     * : The package UUID.
     *
     * @param list<string> $args
     */
    public function resume(array $args): void
    {
        $result = (new PackageService(new PackageRepository()))->resume((string) ($args[0] ?? ''));
        if (is_wp_error($result)) {
            \WP_CLI::error($result->get_error_message());
        }

        \WP_CLI::success(sprintf('Resumed package "%s".', (string) ($result['name'] ?? '')));
    }
}
