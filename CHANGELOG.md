# Changelog

All notable changes to this plugin are documented in this file.
This project adheres to [Semantic Versioning](https://semver.org/).

<!-- new releases inserted below this line -->

## [1.0.76] - 2026-12-28

### Maintenance
- remove WWID-2439 capture images


## [1.0.75] - 2026-12-28

### Fixed
- **cheque:** skip rows whose cheque number already has an order (WWID-3432) (#19)


## [1.0.74] - 2026-12-28

### Added
- **importer:** import packages, org/individual/bundle flows, chunked member runs (#20)


## [1.0.73] - 2026-12-15

### Added
- **cheque:** stamp lockbox origin source type on imports (WWID-3150) (#18)


## [1.0.72] - 2026-11-23

### Maintenance
- sync PR template stub with agent-first spec (#17)


## [1.0.71] - 2026-11-10

### Maintenance
- **deps:** consume dependencies from wicket-wp-account-centre (WWID-2980) (#16)


## [1.0.70] - 2026-11-04

### Fixed
- **cheque:** answer the discount veto on cheque imports (WWID-2628) (#15)

### Documentation
- adopt the stack PR template format #norelease


## [1.0.69] - 2026-10-15

### Added
- **lockbox:** scope renewal coupons to the entitled member (WWID-2616) (#13)


## [1.0.68] - 2026-10-15

### Documentation
- reword code comments (banned term) (#12)


## [1.0.67] - 2026-10-15

### Fixed
- **lockbox:** land clean phase-2 drains in completed (WWID-2772) (#11)


## [1.0.66] - 2026-10-08

### Added
- **lockbox:** show batch label on importer admin surfaces (WWID-2708) (#10)


## [1.0.65] - 2026-10-06

### Fixed
- **lockbox:** verify coupon application before stamping attribution (WWID-2628)


## [1.0.64] - 2026-10-04

### Fixed
- never send a JSON list as person attributes on create


## [1.0.63] - 2026-10-01

### Maintenance
- **ci:** fail closed when main moves before release push (#9)


## [1.0.62] - 2026-09-30

### Fixed
- **upload:** guard money-key reads and drop dead staging counter (WWID-2665) (#8)


## [1.0.61] - 2026-09-24

### Fixed
- **importer:** warn on external_id flags at phase-1 finalize (WWID-2629)


## [1.0.60] - 2026-09-24

### Fixed
- **cheque:** create order with its customer set (WWID-2605)


## [1.0.59] - 2026-09-24

### Fixed
- **cheque:** populate order billing from MDP person and primary address (WWID-2630)


## [1.0.58] - 2026-09-24

### Fixed
- **importer:** scope discounts to the renewed membership (WWID-2628)
- **importer:** scope bundle-renewal mapping guard to per-item, not per-order


## [1.0.57] - 2026-09-21

### Fixed
- **cheque:** create order with its customer set (WWID-2605) (#6)


## [1.0.56] - 2026-09-16

### Fixed
- subscribe to renamed wicket_mship_bundle_renewal_charge_tier_product


## [1.0.55] - 2026-09-11

### Fixed
- **csv:** text-force long digit ids in exports (WWID-2547)


## [1.0.54] - 2026-09-07

### Fixed
- **cheque:** peer-review follow-ups on abandon cleanup (WWID-2437)


## [1.0.53] - 2026-09-07

### Fixed
- **cheque:** order cleanup recovery + D3 order links (WWID-2437)


## [1.0.52] - 2026-09-04

### Fixed
- **cheque:** poll import progress every 5s (WWID-2439)


## [1.0.51] - 2026-09-04

### Added
- **cheque:** live import progress and humanized states (WWID-2439)


## [1.0.50] - 2026-09-03

### Fixed
- **cheque:** six-fix peer review follow-ups (WWID-2436/2437/2442)


## [1.0.49] - 2026-09-03

### Fixed
- **cheque:** apply role discounts to lockbox orders (WWID-2436)


## [1.0.48] - 2026-09-03

### Fixed
- **cheque:** lockbox surfaces render cheque columns only (WWID-2441)


## [1.0.47] - 2026-09-03

### Added
- **cheque:** flag non-numeric order totals at validation (WWID-2442)


## [1.0.46] - 2026-09-03

### Fixed
- **cheque:** single History row per lockbox import (WWID-2440)


## [1.0.45] - 2026-09-03

### Fixed
- **cheque:** peer-review follow-ups for the abandon flow (WWID-2437)


## [1.0.44] - 2026-09-03

### Added
- **cheque:** abandon/clear a pending_review batch (WWID-2437)


## [1.0.43] - 2026-09-03

### Fixed
- **cheque:** accept bank "Amount" header for order_total (WWID-2438)


## [1.0.42] - 2026-09-02

### Added
- batch ID in Woo Analytics reporting and orders list (WWID-2428)


## [1.0.41] - 2026-08-28

### Added
- **phase2:** reconcile lockbox records against their own orders


## [1.0.40] - 2026-08-27

### Fixed
- **bulk-import:** replace static spl_object_id cache with instance memoization in ColumnDefinition


## [1.0.39] - 2026-08-27

### Fixed
- **admin:** outgun WC core block-label rule on Batch ID help tip


## [1.0.38] - 2026-08-26

### Fixed
- **import:** report subscription ids and extension columns in results CSV


## [1.0.37] - 2026-08-26

### Fixed
- **admin:** scope asset loading after review findings


## [1.0.36] - 2026-08-26

### Fixed
- **admin:** batch ID field formatting on order edit screen


## [1.0.35] - 2026-08-26

### Fixed
- **importer:** gate single-candidate payment matches on the amount, suppress customer emails by default


## [1.0.34] - 2026-08-26

### Fixed
- **importer:** make mappings seeding self-healing, not drift-bound


## [1.0.33] - 2026-08-26

### Fixed
- **importer:** fail fast on unresolvable members, never guest orders


## [1.0.32] - 2026-08-21

### Fixed
- **importer:** spacing below cheque review summary, per-asset cache-bust


## [1.0.31] - 2026-08-21

### Added
- **importer:** gate Cheque Review tab, bare tab becomes cheque queue


## [1.0.30] - 2026-08-21

### Fixed
- **importer:** enforce session flow server-side, scope D3 to bulk orders


## [1.0.29] - 2026-08-21

### Fixed
- **importer:** skip cheque rows with an existing On Hold order (D3)


## [1.0.28] - 2026-08-21

### Added
- **importer:** cheque upload UI on the Upload tab (lockbox Story 1)

### Documentation
- **importer:** correct stale stub docblocks in ChequeReviewPage
- add PR description template #norelease


## [1.0.27] - 2026-08-20

### Added
- **importer:** Phase 2 admin parity in Import History (M8, WWID-2108)
- **importer:** payment CSV upload endpoint + review UI control (M7, Story 9)

### Fixed
- **importer:** fatal on admin_init from stale DbInstaller namespace in drift-notice hooks


## [1.0.26] - 2026-08-19

### Added
- **importer:** Phase 2 payment matching engine + REST (Slice 5, gated off by default)


## [1.0.25] - 2026-08-19

### Fixed
- **importer:** peer-review fixes (SKU discount + sync ordering + tierPostId)


## [1.0.24] - 2026-08-19

### Other
- fix+feat(importer): Story 1 sync seam + Story 6 user-role-keyed mappings


## [1.0.23] - 2026-08-19

### Added
- **importer:** batch IDs on orders and subscriptions (Slice 4.5, Stories 12-13)

### Fixed
- **importer:** renewal meta on all membership-linked order and subscription items
- **importer:** live-test fixes for the cheque flow end-to-end run


## [1.0.22] - 2026-08-19

### Added
- **importer:** cheque upload endpoint + phase1 closeout (cap, timestamps, conflicting_roles)


## [1.0.21] - 2026-08-19

### Fixed
- **admin:** flagged-rows table covered the first data row with its sticky header


## [1.0.20] - 2026-08-18

### Fixed
- **importer:** export "skipped" instead of "pending" in results CSV


## [1.0.19] - 2026-08-18

### Fixed
- **import:** require first and last name on bulk import (#2)


## [1.0.18] - 2026-08-17

### Fixed
- **admin:** spacing between batch actions and Rows heading on History detail


## [1.0.17] - 2026-08-17

### Fixed
- **admin:** opaque frozen headers + sticky header row on flagged-rows table


## [1.0.16] - 2026-08-17

### Fixed
- **admin:** freeze first three columns on flagged-rows table


## [1.0.15] - 2026-08-14

### Added
- **importer:** human-readable progress column in History list


## [1.0.14] - 2026-08-14

### Added
- **importer:** clear-session action column in History list


## [1.0.13] - 2026-08-14

### Fixed
- **importer:** add escape hatch for stuck import sessions


## [1.0.12] - 2026-08-14

### Fixed
- **importer:** show "Skipped" instead of "Pending" for rows excluded by validation


## [1.0.11] - 2026-08-13

### Other
- Prevent text from wrapping onto a new line. This fixes the issue when the table shows content in a stacked way.


## [1.0.10] - 2026-08-13

### Fixed
- **importer:** count conflict rows in cheque review summary and table


## [1.0.9] - 2026-08-13

### Fixed
- **importer:** surface skipped/conflict rows in import summary


## [1.0.8] - 2026-08-12

### Fixed
- **dates:** prevent inverted end<=start window on legacy memberships builds (WWID-2199)


## [1.0.7] - 2026-08-11

### Fixed
- **dates:** anchor imported membership dates to the admit start


## [1.0.6] - 2026-08-11

### Added
- **importer:** inline no-order subscription creator as default handler

### Fixed
- **importer:** split cheque subscription hook from OBA create-seam


## [1.0.5] - 2026-08-10

### Added
- **importer:** add wicket_import_manual_entry_enabled filter #patch


## [1.0.4] - 2026-08-10

### Added
- **importer:** add column order + label override filters


## [1.0.3] - 2026-08-09

_Maintenance release; no recorded changes._


# Changelog

All notable changes to this plugin are documented in this file.
This project adheres to [Semantic Versioning](https://semver.org/).

## [1.0.2] - 2026-08-09

### Maintenance
- update dependencies

## [1.0.1] - 2026-08-05

### Added
- **importer:** add sample template url filter hook
- **importer:** add the cheque Phase 1 Review UI + pending_review gate (WWID-2026)

### Changed
- adopt plugin-init pattern (instance plugin_setup)
- **importer:** pass membershipPostId into SubscriptionCreator::create (WWID-2028)

### CI
- **importer:** add automated release infrastructure

### Maintenance
- update dependencies
- **importer:** drop jetpack-autoloader #norelease
