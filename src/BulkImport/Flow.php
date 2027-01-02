<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport;

use WicketImporter\BulkImport\Subscriptions\ChecksAvailability;
use WicketImporter\BulkImport\Subscriptions\RowProcessor;
use WicketImporter\ValueObjects\ColumnDefinition;

/**
 * One import flow, as a new flow registers it with FlowRegistry.
 *
 * A flow is the record contract of a staged session: its key, its CSV columns and the
 * RowProcessor that turns a row into a record. Registering a flow is the only step a
 * new flow needs. The import code reads the registry, so it needs no edit to Flows,
 * ColumnOrder, BatchProcessor, UploadController or PackageService.
 *
 * The five shipped flows (member, individual, org, bundle and cheque) stay where they
 * are. The registry lists them through a small adapter that points at the existing code.
 */
interface Flow extends ChecksAvailability
{
    /**
     * The flow key. It is stored in batches.import_flow, so it has 20 characters at
     * most: a lower-case letter, then lower-case letters, digits and underscores.
     */
    public function key(): string;

    /**
     * A short name for screens.
     */
    public function label(): string;

    /**
     * The CSV columns of the flow's staged rows.
     *
     * @return list<ColumnDefinition>
     */
    public function columns(): array;

    /**
     * The processor that handles one row of the flow. Null means the engine's own
     * processor for the key (the shipped flows register theirs in WicketImporter).
     */
    public function processor(): ?RowProcessor;

    /**
     * True when a package step may name this flow.
     */
    public function isPackageFlow(): bool;
}
