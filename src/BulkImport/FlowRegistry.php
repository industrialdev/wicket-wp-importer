<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport;

use InvalidArgumentException;

/**
 * The registry of import flows that the importer does not ship.
 *
 * A new flow calls FlowRegistry::register() once, on the action
 * wicket_import_register_flows. Flows::all(), Flows::packageImportFlows() and
 * Flows::isPackageImportFlow() then include it, ColumnOrder::flowColumns() returns its
 * columns, and BatchProcessor uses its processor. The five shipped flows are not
 * registered here and cannot be replaced: get() lists them through ShippedFlow.
 */
final class FlowRegistry
{
    /** A flow key fits batches.import_flow (varchar(20)) and survives sanitize_key(). */
    private const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,19}$/';

    /** @var array<string,Flow> */
    private static array $flows = [];

    /**
     * Register a flow. Registering the same key again replaces the earlier flow.
     *
     * @throws InvalidArgumentException When the key is not valid or names a shipped flow.
     */
    public static function register(Flow $flow): void
    {
        $key = $flow->key();

        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The flow key "%s" is not valid. Use a lower-case letter, then lower-case letters, digits or underscores, 20 characters at most.',
                $key
            ));
        }
        if (in_array($key, self::shippedKeys(), true)) {
            throw new InvalidArgumentException(sprintf('"%s" is a shipped flow and cannot be registered.', $key));
        }

        self::$flows[$key] = $flow;
    }

    /**
     * Remove a registered flow. A shipped flow cannot be removed.
     */
    public static function unregister(string $key): void
    {
        unset(self::$flows[$key]);
    }

    /**
     * Remove every registered flow. For tests.
     */
    public static function reset(): void
    {
        self::$flows = [];
    }

    /**
     * A flow that was registered, or null. It never returns a shipped flow.
     */
    public static function find(string $key): ?Flow
    {
        return self::$flows[$key] ?? null;
    }

    /**
     * A registered flow, or the adapter for a shipped flow, or null.
     */
    public static function get(string $key): ?Flow
    {
        if (isset(self::$flows[$key])) {
            return self::$flows[$key];
        }

        return in_array($key, self::shippedKeys(), true) ? new ShippedFlow($key) : null;
    }

    /**
     * The keys of the registered flows, in registration order.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::$flows);
    }

    /**
     * The keys of the registered flows that a package step may name.
     *
     * @return list<string>
     */
    public static function packageKeys(): array
    {
        return array_keys(array_filter(self::$flows, static fn (Flow $flow): bool => $flow->isPackageFlow()));
    }

    /**
     * @return list<string>
     */
    private static function shippedKeys(): array
    {
        return [Flows::MEMBER, Flows::INDIVIDUAL, Flows::ORG, Flows::BUNDLE, Flows::CHEQUE];
    }
}
