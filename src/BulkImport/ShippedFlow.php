<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport;

use WicketImporter\BulkImport\Subscriptions\RowProcessor;
use WicketImporter\Support\ColumnOrder;

/**
 * Lists one of the five shipped flows in the registry.
 *
 * It only points at the existing code: the columns come from ColumnOrder, and the
 * processor stays the one that WicketImporter registers with the engine (null here).
 * Nothing moves, so the cheque and member flows run from the same code as before.
 *
 * @internal Built by FlowRegistry. It is not a way to replace a shipped flow.
 */
final class ShippedFlow implements Flow
{
    private const LABELS = [
        Flows::MEMBER     => 'Members',
        Flows::INDIVIDUAL => 'Individual memberships',
        Flows::ORG        => 'Organization memberships',
        Flows::BUNDLE     => 'Membership bundles',
        Flows::CHEQUE     => 'Cheques (lockbox)',
    ];

    public function __construct(private readonly string $key) {}

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return self::LABELS[$this->key] ?? $this->key;
    }

    public function columns(): array
    {
        return ColumnOrder::flowColumns($this->key);
    }

    public function processor(): ?RowProcessor
    {
        return null;
    }

    public function isPackageFlow(): bool
    {
        return $this->key !== Flows::CHEQUE;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function unavailableMessage(): string
    {
        return '';
    }
}
