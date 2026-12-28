<?php

declare(strict_types=1);

namespace WicketImporter\Support;

use WicketImporter\ValueObjects\ColumnDefinition;

/**
 * Baseline person columns the core itself understands.
 *
 * The importer core is generic (AD1): it registers no client-specific columns.
 * But it does need a universal person identity (email + names) to drive MDP
 * lookup and WP user seeding (see ImportPipeline::extractPerson / guessPerson).
 *
 * These three columns are ALWAYS contributed to the registered column set via
 * {@see mergeWith()}, on top of which an extension's domain columns are layered.
 * AD1 governs domain KNOWLEDGE (OBA/Bar-ID/cheque), not baseline identity
 * plumbing: an extension declares only its domain columns (e.g. OBA's
 * admit_date/type) and inherits first_name/last_name/email for free, instead
 * of re-registering the whole identity set.
 *
 * The aliases mirror the keys ImportPipeline::guessPerson() already tolerates,
 * so a CSV written from this template round-trips through the parser without an
 * extension needing to map anything.
 */
final class DefaultColumns
{
    /**
     * Global gender enum values. X = don't want to specify. A client with a
     * narrower set (e.g. OBA accepts M/F only) overrides the gender column by
     * canonical key via {@see mergeWith()}.
     */
    public const GENDER_VALUES = ['M', 'F', 'X'];

    /**
     * Core's generic cheque (lockbox) columns (WWID-2441): the order total and
     * check number every bank file carries. The member identifier is
     * client-specific (OBA: bar_id) and joins via the
     * wicket_import_cheque_columns filter at the resolution sites (REST upload/
     * run and the admin validation tables), which all read THIS factory so
     * every surface agrees on the contract.
     *
     * Presentation overrides (wicket_import_csv_column_labels/order) describe
     * the member import and cannot distinguish flows, so consumers of this set
     * skip applyClientOverrides (WWID-2441 peer review).
     *
     * @return list<ColumnDefinition>
     */
    public static function cheque(): array
    {
        return [
            new ColumnDefinition(
                key: 'order_total',
                label: __('Order Total', 'wicket-wp-importer'),
                required: true,
                // Bank lockbox files label the total "Amount" (WWID-2438).
                aliases: ['amount'],
                validators: [['type' => 'required'], ['type' => 'numeric']],
            ),
            new ColumnDefinition(
                key: 'check_id',
                label: __('Check #', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
        ];
    }

    /**
     * Core's individual-membership export column set (flow 'individual').
     *
     * Mirrors the header contract the memberships plugin's Import_Controller
     * reads for individual memberships (Person_Membership_UUID, Person_UUID,
     * Membership_Tier_UUID, explicit dates, optional bundle UUID). This is the
     * export/migration shape: the membership already exists in the MDP. The
     * 'member' flow remains the onboarding shape (person identity, tier from an
     * extension hook, dates from the tier config).
     *
     * @return list<ColumnDefinition>
     */
    public static function individual(): array
    {
        return [
            new ColumnDefinition(
                key: 'person_membership_uuid',
                label: __('Person Membership UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
                dedup: true,
            ),
            new ColumnDefinition(
                key: 'person_uuid',
                label: __('Person UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'membership_tier_uuid',
                label: __('Membership Tier UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'membership_type',
                label: __('Membership Type', 'wicket-wp-importer'),
            ),
            new ColumnDefinition(
                key: 'starts_at',
                label: __('Starts At', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'ends_at',
                label: __('Ends At', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'expires_at',
                label: __('Expires At', 'wicket-wp-importer'),
            ),
            new ColumnDefinition(
                key: 'membership_bundle_uuid',
                label: __('Membership Bundle UUID', 'wicket-wp-importer'),
            ),
            new ColumnDefinition(
                key: 'previous_external_id',
                label: __('Previous External ID', 'wicket-wp-importer'),
            ),
            new ColumnDefinition(
                key: 'skip_approval',
                label: __('Skip Approval', 'wicket-wp-importer'),
            ),
        ];
    }

    /**
     * Core's organization-membership column set (flow 'org').
     *
     * Mirrors the header contract wicket-wp-memberships' Import_Controller
     * reads for organization memberships (Organization_Membership_UUID,
     * Organization_UUID, Membership_Tier_UUID, ...). Column keys are the
     * snake_case canonical form; the parser's alias-aware header matching
     * accepts the legacy Mixed_Case spellings without an alias list.
     *
     * Dates carry only a required check: real MDP exports use more than one
     * date spelling, so the row adapter parses them (Utilities::get_mdp_day_*)
     * and fails the row with a precise message instead of the strict
     * YYYY-MM-DD validator rejecting a whole file at upload.
     *
     * @return list<ColumnDefinition>
     */
    public static function org(): array
    {
        return [
            new ColumnDefinition(
                key: 'organization_membership_uuid',
                label: __('Organization Membership UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
                dedup: true,
            ),
            new ColumnDefinition(
                key: 'organization_uuid',
                label: __('Organization UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'membership_tier_uuid',
                label: __('Membership Tier UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'membership_owner_uuid',
                label: __('Membership Owner UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'organization',
                label: __('Organization', 'wicket-wp-importer'),
            ),
            new ColumnDefinition(
                key: 'organization_identifying_number',
                label: __('Organization Identifying Number', 'wicket-wp-importer'),
            ),
            new ColumnDefinition(
                key: 'max_assignments',
                label: __('Max Assignments', 'wicket-wp-importer'),
                aliases: ['membership_seats'],
                validators: [['type' => 'numeric']],
            ),
            new ColumnDefinition(
                key: 'starts_at',
                label: __('Starts At', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'ends_at',
                label: __('Ends At', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'expires_at',
                label: __('Expires At', 'wicket-wp-importer'),
            ),
            new ColumnDefinition(
                key: 'previous_external_id',
                label: __('Previous External ID', 'wicket-wp-importer'),
            ),
            new ColumnDefinition(
                key: 'skip_approval',
                label: __('Skip Approval', 'wicket-wp-importer'),
            ),
        ];
    }

    /**
     * Core's bundle column set (flow 'bundle').
     *
     * Mirrors the header contract Bundle_Import_Controller reads: the bundle's
     * MDP UUID, name, the wicket_mship_bcfg config post ID, the owning org and
     * owner UUIDs, and the explicit date window.
     *
     * @return list<ColumnDefinition>
     */
    public static function bundle(): array
    {
        return [
            new ColumnDefinition(
                key: 'membership_bundle_uuid',
                label: __('Membership Bundle UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
                dedup: true,
            ),
            new ColumnDefinition(
                key: 'name',
                label: __('Name', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'bundle_config_id',
                label: __('Bundle Config ID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required'], ['type' => 'numeric']],
            ),
            new ColumnDefinition(
                key: 'organization_uuid',
                label: __('Organization UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'owner_uuid',
                label: __('Owner UUID', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'starts_at',
                label: __('Starts At', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'ends_at',
                label: __('Ends At', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
            ),
            new ColumnDefinition(
                key: 'expires_at',
                label: __('Expires At', 'wicket-wp-importer'),
            ),
            new ColumnDefinition(
                key: 'external_id',
                label: __('External ID', 'wicket-wp-importer'),
            ),
        ];
    }

    /**
     * The baseline bulk-import column set.
     *
     * @return list<ColumnDefinition>
     */
    public static function bulk(): array
    {
        // NOTE: callers should prefer mergeWith() so extension domain columns
        // are layered on top of this baseline. Call bulk() directly only when
        // you explicitly want the identity-only set.

        return [
            new ColumnDefinition(
                key: 'first_name',
                label: __('First Name', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
                aliases: ['first', 'firstname', 'given name', 'given_name', 'forename'],
            ),
            new ColumnDefinition(
                key: 'last_name',
                label: __('Last Name', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required']],
                aliases: ['last', 'lastname', 'family name', 'family_name', 'surname'],
            ),
            new ColumnDefinition(
                key: 'email',
                label: __('Email Address', 'wicket-wp-importer'),
                required: true,
                validators: [['type' => 'required'], ['type' => 'email']],
                dedup: true,
                aliases: ['email address', 'email_address', 'e-mail', 'e mail', 'mail'],
            ),
        ];
    }

    /**
     * Optional bundle-link column accepted by the member flow, kept OUT of the
     * baseline set so existing templates, validation tables and CSV exports
     * keep their exact column positions. UploadStager appends it to the member
     * column set at parse time (the parser only keeps registered columns), so a
     * CSV carrying Membership_Bundle_UUID is accepted; rows without the header
     * never produce the column in exports (ColumnOrder appends unregistered row
     * keys only when present). When present, ImportAdapter creates the
     * membership through that bundle.
     */
    public static function memberBundleLink(): ColumnDefinition
    {
        return new ColumnDefinition(
            key: 'membership_bundle_uuid',
            label: __('Membership Bundle UUID', 'wicket-wp-importer'),
        );
    }

    /**
     * Reusable person-profile column bundle with pre-wired format validators.
     *
     * Generic contact + demographic fields any client might collect: address
     * (2 lines), city, US state, ZIP, phone, fax, birthdate, and gender. These
     * live in core (not a client extension) because they are reusable plumbing,
     * not domain knowledge: a future client collecting the same fields should
     * not have to re-declare them. AD1 governs client-specific KNOWLEDGE; a
     * postal address is universal.
     *
     * Columns carry FORMAT validators only (us_state / zip / phone / date /
     * enum). Required-ness is opt-in: pass the canonical keys of the fields a
     * client mandates and they get required=true (header mandatory) plus a
     * RequiredValidator spec (cell non-empty). A client that collects a field
     * optionally still gets format validation on non-empty values.
     *
     * Gender defaults to the {@see GENDER_VALUES} enum (M/F/X). A client with a
     * narrower gender set overrides the gender column by key.
     *
     * @param list<string> $required Canonical keys to mark mandatory (header + value).
     *
     * @return list<ColumnDefinition>
     */
    public static function profile(array $required = []): array
    {
        $required = array_values(array_filter($required, 'is_string'));
        $isRequired = static fn (string $key): bool => in_array($key, $required, true);

        $make = static function (string $key, string $label, array $aliases, array $validators) use ($isRequired): ColumnDefinition {
            return new ColumnDefinition(
                key: $key,
                label: $label,
                required: $isRequired($key),
                validators: $isRequired($key) ? array_merge([['type' => 'required']], $validators) : $validators,
                aliases: $aliases,
            );
        };

        return [
            $make(
                'address_1',
                __('Address Line 1', 'wicket-wp-importer'),
                ['address1', 'address line one', 'address 1', 'street', 'street address'],
                []
            ),
            $make(
                'address_2',
                __('Address Line 2', 'wicket-wp-importer'),
                ['address2', 'address line two', 'address 2', 'unit', 'apt'],
                []
            ),
            $make(
                'city',
                __('City', 'wicket-wp-importer'),
                ['town', 'locality'],
                []
            ),
            $make(
                'state',
                __('State', 'wicket-wp-importer'),
                ['st', 'state province', 'province', 'region'],
                [['type' => 'us_state']]
            ),
            $make(
                'zip',
                __('ZIP', 'wicket-wp-importer'),
                ['zip code', 'zip_code', 'postal code', 'postal_code', 'postcode', 'postal'],
                [['type' => 'zip']]
            ),
            $make(
                'phone',
                __('Phone', 'wicket-wp-importer'),
                ['phone number', 'phone_number', 'telephone', 'tel', 'mobile', 'cell'],
                [['type' => 'phone']]
            ),
            $make(
                'fax',
                __('Fax', 'wicket-wp-importer'),
                ['fax number', 'fax_number', 'facsimile'],
                [['type' => 'phone']]
            ),
            $make(
                'birthdate',
                __('Birthdate', 'wicket-wp-importer'),
                ['birth date', 'birth_date', 'dob', 'date of birth', 'birthday', 'birthdate (ymd)'],
                [['type' => 'date']]
            ),
            $make(
                'gender',
                __('Gender', 'wicket-wp-importer'),
                ['sex'],
                [['type' => 'enum', 'values' => self::GENDER_VALUES]]
            ),
        ];
    }

    /**
     * Merge the baseline identity columns with an extension's column set.
     *
     * Core always contributes first_name/last_name/email (the universal person
     * identity that drives MDP lookup and WP user seeding). Extension-supplied
     * columns are layered on top, keyed by canonical key: an extension entry
     * whose key matches a baseline column OVERRIDES it (so a client can
     * intentionally redefine email validation/required-ness/header-matching);
     * non-matching keys are additive.
     *
     * This is the single merge all three resolveColumns() call sites converge
     * on, so identity plumbing is declared once and every extension inherits it.
     *
     * @param list<ColumnDefinition> $extensionColumns
     *
     * @return list<ColumnDefinition>
     */
    public static function mergeWith(array $extensionColumns): array
    {
        $merged = [];
        foreach (self::bulk() as $column) {
            $merged[$column->key] = $column;
        }
        foreach ($extensionColumns as $column) {
            $merged[$column->key] = $column;
        }

        return array_values($merged);
    }
}
