<?php

declare(strict_types=1);

namespace WicketImporter\CLI;

use WicketImporter\BulkImport\Database\DbInstaller;

/**
 * Run the importer database migration from WP-CLI.
 *
 * The migration also runs on the first request after a deploy. This command lets
 * an operator run it on purpose, straight after activating the new code and before
 * traffic reaches the site, and read the result.
 */
final class MigrateCommand
{
    /**
     * Migrate the importer database to the current version and report the result.
     *
     * Only one request migrates at a time. The command exits with an error when
     * another request holds the lock or when columns, indexes or tables are still
     * missing after the run. Run it again after a lock error.
     *
     * ## EXAMPLES
     *
     *     wp wicket-import migrate
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc_args
     */
    public function __invoke(array $args, array $assoc_args): void
    {
        $installed = get_option('wicket_import_db_version');
        $installed = is_string($installed) ? $installed : '';

        if ($installed === WICKET_IMPORT_DB_VERSION) {
            $issues = DbInstaller::schemaIssues();
            if ($issues === []) {
                \WP_CLI::success(sprintf('The importer database is current (%s).', WICKET_IMPORT_DB_VERSION));

                return;
            }

            \WP_CLI::warning('The stored version is current but the schema is incomplete. Running the migration.');
        }

        $result = DbInstaller::migrate($installed);

        if ($result === 'migrated') {
            \WP_CLI::success(sprintf(
                'Migrated the importer database from %s to %s.',
                $installed !== '' ? $installed : 'no version',
                WICKET_IMPORT_DB_VERSION
            ));

            return;
        }

        if ($result === 'locked') {
            \WP_CLI::error('Another request is migrating the importer database. Run the command again.');
        }

        \WP_CLI::error(sprintf(
            'The migration ran but the schema is incomplete: %s.',
            implode(', ', DbInstaller::schemaIssues())
        ));
    }
}
