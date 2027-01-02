<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Package;

/**
 * One package at a time on a site.
 *
 * Two packages that run together would collide on users, organizations and the queue. The
 * lock is one row in wicket_import_locks. A package takes it when a step starts, keeps it
 * while a chain runs and between steps of a driven package, and releases it when no chain is
 * running: the package is idle, done, failed, halted, or waits for an operator's Accept.
 *
 * Taking the lock is an INSERT IGNORE: zero affected rows means it is held, and no error text
 * is parsed. Every chunk of a package's step refreshes the row (a beat and a new expiry of ten
 * minutes). A lock that nobody refreshes expires, and one caller takes it over with a
 * conditional UPDATE on the exact expired row.
 *
 * The owner is the package's UUID. The constant WICKET_IMPORT_PACKAGE_LOCK set to false turns
 * the lock off.
 */
final class PackageLock
{
    /** The one row of the table. */
    private const KEY = 'package_run';

    /** Seconds until an unrefreshed lock expires. */
    public const TTL = 600;

    /**
     * True unless the constant WICKET_IMPORT_PACKAGE_LOCK is false.
     */
    public static function enabled(): bool
    {
        return !(defined('WICKET_IMPORT_PACKAGE_LOCK') && WICKET_IMPORT_PACKAGE_LOCK === false);
    }

    /**
     * Take the lock for a package, or keep it when the package already holds it. False when
     * another package holds a lock that has not expired.
     */
    public static function acquire(string $packageId): bool
    {
        if (!self::enabled()) {
            return true;
        }

        global $wpdb;
        $table = self::table();
        $expires = self::expiry();
        $numericId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}wicket_import_packages WHERE package_id = %s",
            $packageId
        ));

        $inserted = (int) $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$table} (lock_key, owner_token, package_id, beat, expires_at) VALUES (%s, %s, %d, 0, %s)",
            self::KEY,
            $packageId,
            $numericId,
            $expires
        ));
        if ($inserted === 1) {
            return true;
        }

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT owner_token, expires_at FROM {$table} WHERE lock_key = %s",
            self::KEY
        ), ARRAY_A);
        if (!is_array($row)) {
            return false;
        }

        if ((string) $row['owner_token'] === $packageId) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET beat = beat + 1, expires_at = %s WHERE lock_key = %s AND owner_token = %s",
                $expires,
                self::KEY,
                $packageId
            ));

            return true;
        }

        if (strtotime((string) $row['expires_at'] . ' UTC') > time()) {
            return false;
        }

        // The holder's lock expired. One caller takes it over: the UPDATE matches only the
        // exact expired row, so a second caller updates nothing.
        $taken = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET owner_token = %s, package_id = %d, beat = 0, expires_at = %s
             WHERE lock_key = %s AND owner_token = %s AND expires_at = %s",
            $packageId,
            $numericId,
            $expires,
            self::KEY,
            (string) $row['owner_token'],
            (string) $row['expires_at']
        ));

        return $taken === 1;
    }

    /**
     * Refresh the lock of a package at the start of a chunk. False when another package holds
     * it: the chunk then stops at once. A lock row that is gone (the lock came in while the
     * run was under way) is taken again when it is free.
     */
    public static function touch(string $packageId): bool
    {
        if (!self::enabled()) {
            return true;
        }

        global $wpdb;
        $updated = (int) $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET beat = beat + 1, expires_at = %s WHERE lock_key = %s AND owner_token = %s',
            self::expiry(),
            self::KEY,
            $packageId
        ));

        return $updated === 1 || self::acquire($packageId);
    }

    /**
     * Release the lock when this package holds it. A lock that another package holds stays.
     */
    public static function release(string $packageId): void
    {
        if (!self::enabled()) {
            return;
        }

        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . self::table() . ' WHERE lock_key = %s AND owner_token = %s',
            self::KEY,
            $packageId
        ));
    }

    /**
     * Who holds the lock now, or null.
     *
     * @return array{package_id: string, expires_at: string, beat: int}|null
     */
    public static function holder(): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT owner_token, expires_at, beat FROM ' . self::table() . ' WHERE lock_key = %s',
            self::KEY
        ), ARRAY_A);

        return is_array($row)
            ? ['package_id' => (string) $row['owner_token'], 'expires_at' => (string) $row['expires_at'], 'beat' => (int) $row['beat']]
            : null;
    }

    private static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'wicket_import_locks';
    }

    private static function expiry(): string
    {
        return gmdate('Y-m-d H:i:s', time() + self::TTL);
    }
}
