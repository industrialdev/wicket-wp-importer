<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Package;

/**
 * Where a package was created, and whether this site is still that place.
 *
 * A database copied from production to staging carries its packages with it. A package
 * that resumes there can write to the live MDP or send emails, and MDP writes cannot be
 * undone. Every package is stamped when it is created. Every action that starts work
 * compares this site with the stamp and ends before any write when they differ.
 *
 * The stamp holds the site URL, the home URL, the environment type, the MDP API host and a
 * hash of the database host and name from the site configuration. A copied database does
 * not carry the configuration, so the hash differs on the copy.
 *
 * The constant WICKET_IMPORT_ORIGIN_CHECK set to false turns the check off.
 */
final class OriginStamp
{
    /**
     * The stamp of this site.
     *
     * @return array{site_url: string, home_url: string, environment: string, mdp_host: string, db_hash: string}
     */
    public static function current(): array
    {
        return [
            'site_url'    => (string) (function_exists('site_url') ? site_url() : ''),
            'home_url'    => (string) (function_exists('home_url') ? home_url() : ''),
            'environment' => (string) (function_exists('wp_get_environment_type') ? wp_get_environment_type() : ''),
            'mdp_host'    => self::mdpHost(),
            'db_hash'     => hash('sha256', (defined('DB_HOST') ? (string) DB_HOST : '') . '|' . (defined('DB_NAME') ? (string) DB_NAME : '')),
        ];
    }

    /**
     * True unless the constant WICKET_IMPORT_ORIGIN_CHECK is false.
     */
    public static function enabled(): bool
    {
        return !(defined('WICKET_IMPORT_ORIGIN_CHECK') && WICKET_IMPORT_ORIGIN_CHECK === false);
    }

    /**
     * The fields of the stored stamp that differ from this site. An empty list means the
     * package belongs here. A package without a stamp (created before the stamp existed)
     * is not checked.
     *
     * @param array<string,mixed>|null $stored The stored stamp, decoded.
     *
     * @return list<string>
     */
    public static function differences(?array $stored): array
    {
        if ($stored === null || $stored === []) {
            return [];
        }

        $current = self::current();
        $different = [];
        foreach ($current as $field => $value) {
            if (array_key_exists($field, $stored) && (string) $stored[$field] !== $value) {
                $different[] = $field;
            }
        }

        return $different;
    }

    /**
     * The host of the MDP API the site is set to use, or an empty string.
     */
    private static function mdpHost(): string
    {
        if (!function_exists('get_option')) {
            return '';
        }

        $settings = (array) get_option('wicket_settings', []);
        $environment = (string) ($settings['wicket_admin_settings_environment'] ?? '');
        if ($environment === '') {
            return '';
        }

        $endpoint = (string) ($settings["wicket_admin_settings_{$environment}_api_endpoint"] ?? '');
        $host = parse_url($endpoint, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }
}
