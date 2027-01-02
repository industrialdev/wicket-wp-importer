<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport;

/**
 * The import flow vocabulary.
 *
 * A flow is the record contract of one staged session: which CSV columns it
 * expects, which RowProcessor turns a row into a record, and whether the
 * engine treats the finished batch as a plain completion or arms a review
 * gate. Kept in one class so the upload routes, the batch engine, the flow
 * guards and the package runner cannot drift apart on string literals.
 *
 *   member      person -> MDP person -> membership CPT (onboarding flow)
 *   individual  MDP individual membership export row (existing membership UUID
 *               + tier UUID + explicit dates) -> membership CPT
 *   org         organization membership row -> membership CPT (existing MDP org
 *               membership UUID referenced from the CSV)
 *   bundle      membership bundle row -> bundle CPT + dates + resync
 *   cheque      lockbox bulk renewal (order + subscription, Phase 1 -> review ->
 *               Phase 2). The only flow whose batch lands in `pending_review`.
 */
final class Flows
{
    public const MEMBER = 'member';
    public const INDIVIDUAL = 'individual';
    public const CHEQUE = 'cheque';
    public const ORG = 'org';
    public const BUNDLE = 'bundle';

    /**
     * Every flow the importer can stage: the five shipped flows, then the flows that
     * were registered with FlowRegistry.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_merge([self::MEMBER, self::INDIVIDUAL, self::ORG, self::BUNDLE, self::CHEQUE], FlowRegistry::keys());
    }

    /**
     * Flows a package step may name (the cheque flow is its own reviewed
     * pipeline and is not driven by packages).
     *
     * @return list<string>
     */
    public static function packageImportFlows(): array
    {
        return array_merge([self::MEMBER, self::INDIVIDUAL, self::ORG, self::BUNDLE], FlowRegistry::packageKeys());
    }

    public static function isPackageImportFlow(string $flow): bool
    {
        return in_array($flow, self::packageImportFlows(), true);
    }
}
