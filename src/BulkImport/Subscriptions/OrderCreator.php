<?php

declare(strict_types=1);

namespace WicketImporter\BulkImport\Subscriptions;

use WicketImporter\BulkImport\MemberData;
use WicketImporter\Services\Logger;
use WicketImporter\Support\OrderAttribution;

/**
 * Creates the On Hold WooCommerce order for one cheque-renewal row: the resolved
 * membership + section + late-fee products as line items, the cheque payment
 * method, associated with the member's WC customer account. Billing fields
 * (primary email + primary address) are pulled from the member's MDP person so
 * invoices render complete (WWID-2630).
 *
 * Generic by design (AD1). Core resolves the WC customer from the authoritative
 * MDP person UUID (the same path ImportAdapter uses), NEVER from any client
 * identifier. A client that keys members on a different identifier (OBA on Bar
 * ID) overrides the resolution via the wicket_import_resolve_order_customer
 * filter; core is agnostic to what that identifier is.
 *
 * Per spec Story 7, the WC order total reflects the resolved product prices (not
 * the CSV order_total, which is the divergence anchor ProductResolver checks).
 * The created order ID feeds SubscriptionCreator::create().
 */
class OrderCreator
{
    /**
     * Default payment method for importer-created orders. Filterable via
     * wicket_import_order_payment_method so a client can route elsewhere.
     */
    public const DEFAULT_PAYMENT_METHOD = 'cheque';

    public function __construct(
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * Create the On Hold order for a row's resolved products.
     *
     * @return OrderResult created (carries the order ID) or failed.
     */
    public function create(MemberData $data, ResolvedProducts $resolved, ?string $batchLabel = null, int $membershipPostId = 0): OrderResult
    {
        if ($resolved->isError()) {
            return OrderResult::failed('Product resolution failed: ' . (string) $resolved->error);
        }

        if (!function_exists('wc_create_order')) {
            return OrderResult::failed('WooCommerce is not available.');
        }

        // Resolve the WC customer. Generic default: MDP person UUID -> WP user
        // (mirrors ImportAdapter::resolveUserId). A client overrides the
        // identifier (e.g. Bar ID -> WP user) via the filter; core never
        // references the client-specific identifier.
        $userId = (int) apply_filters(
            'wicket_import_resolve_order_customer',
            $this->resolveUserIdFromPerson($data),
            $data,
            $resolved
        );

        // A row that resolves no WC customer must never become a guest On Hold
        // order: payment matching (Phase 2) keys on the member's user, and the
        // D3 duplicate check below only runs for a known customer. Live for any
        // client whose membership filter resolves while the customer filter does
        // not (peer review 2026-08-26).
        if ($userId <= 0) {
            return OrderResult::failed('Could not resolve a WooCommerce customer for this row.');
        }

        /*
         * D3: a member with an existing bulk-created On Hold order already
         * awaits payment matching. A second order for the same member would
         * fork the lockbox match, so the row skips with an error for a human
         * to reconcile. Covers previous-run leftovers AND duplicates inside
         * the same run (row N creates the order; row N+k for the same member
         * skips). Scoped to _batch_id-bearing orders so an UNRELATED On Hold
         * order (stuck cart, manual payment) never blocks a renewal (peer
         * review 2026-08-21). Correct under the engine's single-chain,
         * sequential Action Scheduler model; revisit if chunks ever run
         * concurrently (check-then-create is not atomic across processes).
         */
        if ($userId > 0 && function_exists('wc_get_orders')) {
            $existing = wc_get_orders([
                'customer_id' => $userId,
                'status'      => ['on-hold'],
                'limit'       => 1,
                'return'      => 'objects',
                'meta_query'  => [
                    [
                        'key'     => '_batch_id',
                        'compare' => 'EXISTS',
                    ],
                ],
            ]);
            if (is_array($existing) && $existing !== []) {
                $hold = $existing[0];

                return OrderResult::failed(sprintf(
                    'Existing On Hold order #%d for this member; row skipped so payment matching stays unique.',
                    (int) $hold->get_id()
                ));
            }
        }

        /*
         * A cheque number that already carries an order for this member must
         * never fund a second one. The On-Hold guard above only sees orders
         * awaiting payment, so a re-uploaded file after run 1 was reconciled
         * passes it. Scoped to the member because one cheque number can
         * legitimately fund rows for several members on a firm payment.
         * Check-then-create is not atomic across processes; same caveat as
         * the On-Hold guard.
         */
        $checkId = trim((string) ($data->row['check_id'] ?? ''));
        if ($checkId !== '' && $userId > 0 && function_exists('wc_get_orders')) {
            $existingChequeOrders = wc_get_orders([
                'customer_id' => $userId,
                'limit'       => 1,
                'return'      => 'objects',
                'meta_query'  => [
                    [
                        'key'   => '_wicket_import_check_id',
                        'value' => $checkId,
                    ],
                ],
            ]);
            if (is_array($existingChequeOrders) && $existingChequeOrders !== []) {
                return OrderResult::failed(sprintf(
                    'Cheque #%s already has order #%d; row skipped so a payment never matches two orders.',
                    $checkId,
                    (int) $existingChequeOrders[0]->get_id()
                ));
            }
        }

        // The customer must be on the order at creation: wc_create_order fires
        // woocommerce_new_order, and the base plugin's org auto-assign hook
        // resolves the org from the order's customer -- falling back to the
        // current user when it has none (WWID-2605: every order in a batch
        // inherited the importing admin's organization).
        $order = wc_create_order(['customer_id' => $userId]);
        if (is_wp_error($order)) {
            return OrderResult::failed('Could not create the order: ' . $order->get_error_message());
        }

        $this->applyPaymentMethod($order);

        // Story 12: the run's human-readable batch label on every order so
        // bulk and manual (Story 13) orders group under the same _batch_id key.
        if ($batchLabel !== null && $batchLabel !== '') {
            $order->update_meta_data('_batch_id', $batchLabel);
        }

        // Lookup key for the duplicate-cheque guard above.
        if ($checkId !== '') {
            $order->update_meta_data('_wicket_import_check_id', $checkId);
        }

        // WWID-3150: order creation runs outside wp-admin, so core's admin
        // attribution stamping never fires and the Origin column would read
        // "Unknown". Unconditional: every OrderCreator order is a lockbox order.
        OrderAttribution::stamp($order);

        // Line items: membership renewal + sections + late fees + discount
        // products (negative-priced). Returns the count added so a fully-empty
        // set (every product missing) fails closed instead of producing an
        // empty order.
        if ($this->addLineItems($order, $resolved) === 0) {
            return OrderResult::failed('No products could be added to the order.');
        }

        // Billing from MDP: invoices and admin views render the billing address
        // + email, and wc_create_order does NOT copy them from the customer's
        // account. Subscriptions copy this order's billing (SubscriptionCreator),
        // so populating here covers the whole chain. Best-effort: an MDP miss
        // logs and leaves billing empty rather than failing the row.
        $this->applyBillingFromMdp($order, $userId, $data);

        // Coupon-type discounts (WWID-2436): product-type discounts ride in as
        // line items above; coupons apply at order level. apply_coupon returns
        // false/WP_Error on rejection (invalid, expired, usage limits) instead
        // of throwing — log it, never silently ship a full-price order.
        foreach ($resolved->couponCodes as $couponCode) {
            try {
                $applied = $order->apply_coupon($couponCode);
                if ($applied === false || is_wp_error($applied)) {
                    $this->logger?->warning('Discount coupon rejected by WooCommerce.', [
                        'coupon' => $couponCode,
                        'error'  => is_wp_error($applied) ? $applied->get_error_message() : 'apply_coupon returned false',
                    ]);
                }
            } catch (\Throwable $e) {
                $this->logger?->warning('Discount coupon application threw; continuing.', ['coupon' => $couponCode, 'error' => $e->getMessage()]);
            }
        }

        // Story 5: stamp _membership_post_id_renew on every membership-linked
        // ORDER line item (membership + sections; NOT late fees) so the
        // Memberships plugin recognizes each as a renewal downstream.
        if ($membershipPostId > 0) {
            $this->stampRenewalMetaOnOrderItems($order, $resolved, $membershipPostId);
        }

        $order->calculate_totals();
        // Set status last so status-transition hooks fire on a complete order.
        $order->set_status('on-hold');
        $order->save();

        return OrderResult::created((int) $order->get_id());
    }

    /**
     * Add every resolved product as a qty-1 line item. Missing products are
     * skipped (logged downstream via the resolver's warnings) but do not abort
     * the order, matching the spec's "section/product not mapped -> flag, do
     * not block". Returns the number added.
     *
     * @param object $order
     *
     * @return int
     */
    private function addLineItems(object $order, ResolvedProducts $resolved): int
    {
        $ids = array_values(array_filter(array_merge(
            $resolved->membershipProductId > 0 ? [$resolved->membershipProductId] : [],
            $resolved->sectionProductIds,
            $resolved->lateFeeProductIds,
            // Discount products carry their own negative price (WWID-2436):
            // they reduce the order total to match the member's discounted
            // rate, keeping the order total consistent with the divergence
            // check's expected total.
            $resolved->discountProductIds,
        ), static fn ($id): bool => $id > 0));

        $added = 0;
        foreach ($ids as $productId) {
            $product = function_exists('wc_get_product') ? wc_get_product($productId) : false;
            if ($product === false) {
                continue;
            }
            $order->add_product($product, 1);
            $added++;
        }

        return $added;
    }

    /**
     * Stamp _membership_post_id_renew on the order's membership-linked line
     * items (membership product + section products; late-fee items are not
     * memberships and stay unstamped). Matching is by product ID, qty 1 each.
     */
    private function stampRenewalMetaOnOrderItems(object $order, ResolvedProducts $resolved, int $membershipPostId): void
    {
        if (!method_exists($order, 'get_items')) {
            return;
        }

        $stampable = array_values(array_filter(array_merge(
            $resolved->membershipProductId > 0 ? [$resolved->membershipProductId] : [],
            $resolved->sectionProductIds,
        ), static fn ($id): bool => $id > 0));
        if ($stampable === []) {
            return;
        }

        foreach ($order->get_items() as $item) {
            if (!method_exists($item, 'get_product_id') || !method_exists($item, 'update_meta_data')) {
                continue;
            }
            if (in_array((int) $item->get_product_id(), $stampable, true)) {
                $item->update_meta_data('_membership_post_id_renew', $membershipPostId);
                $item->save();
            }
        }
    }

    /**
     * Populate the order's billing fields from the member's MDP record: names
     * + primary email from the person, primary address from the address list
     * (first active address when none is flagged primary). Only non-empty
     * values are written. Any MDP failure is logged and skipped: billing is a
     * rendering concern, never worth failing a paid renewal over.
     */
    private function applyBillingFromMdp(object $order, int $userId, MemberData $data): void
    {
        if (!method_exists($order, 'set_billing_address')) {
            return;
        }

        $uuid = $this->personUuidForBilling($userId, $data);
        if ($uuid === '') {
            return;
        }

        $client = $this->apiClient();
        if ($client === null) {
            return;
        }

        $billing = [];
        try {
            $person = $client->get("people/{$uuid}");
            $billing = $this->billingFromPerson(is_array($person) ? ($person['data']['attributes'] ?? []) : []);
        } catch (\Throwable $e) {
            $this->logger?->warning('MDP person fetch failed; order billing incomplete.', [
                'person_uuid' => $uuid, 'error' => $e->getMessage(),
            ]);
        }

        try {
            $addresses = $client->get("people/{$uuid}/addresses");
            $address = $this->primaryAddress(is_array($addresses) ? ($addresses['data'] ?? []) : []);
            if ($address !== []) {
                $billing += $address;
            }
        } catch (\Throwable $e) {
            $this->logger?->warning('MDP address fetch failed; order billing incomplete.', [
                'person_uuid' => $uuid, 'error' => $e->getMessage(),
            ]);
        }

        if ($billing !== []) {
            $order->set_billing_address($billing);
        }
    }

    /**
     * The person UUID billing must resolve against: the order's OWN customer.
     * The stack-wide invariant is WP user login == MDP person UUID
     * (wicket_create_wp_user_if_not_exist, CAS role sync), so the resolved
     * customer's login is authoritative even when the client resolved it by
     * another identifier (OBA Bar ID) and the staged row's mdp_uuid is empty.
     * Falls back to the row's person UUID (generic flows) when the login is
     * not UUID-shaped (e.g. an admin-created user).
     */
    private function personUuidForBilling(int $userId, MemberData $data): string
    {
        if ($userId > 0 && function_exists('get_user_by')) {
            $user = get_user_by('id', $userId);
            $login = is_object($user) ? (string) ($user->user_login ?? '') : '';
            if ($this->isUuid($login)) {
                return strtolower($login);
            }
        }

        return $this->isUuid($data->personUuid) ? strtolower($data->personUuid) : '';
    }

    /** Canonical MDP UUID shape; anything else is not a person we can fetch. */
    private function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /**
     * The base plugin's configured MDP SDK client, or null when unavailable.
     */
    private function apiClient(): ?object
    {
        if (!function_exists('wicket_api_client')) {
            return null;
        }
        try {
            $client = wicket_api_client();

            return is_object($client) ? $client : null;
        } catch (\Throwable $e) {
            $this->logger?->warning('wicket_api_client() threw; order billing incomplete.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Billing keys (unprefixed, as WC_Order::set_billing_address expects) from
     * the MDP person attributes. Empty values are dropped so existing data is
     * never blanked.
     *
     * @param array<string,mixed> $attributes MDP person attributes.
     *
     * @return array<string,string>
     */
    private function billingFromPerson(array $attributes): array
    {
        return array_filter([
            'first_name' => (string) ($attributes['given_name'] ?? ''),
            'last_name'  => (string) ($attributes['family_name'] ?? ''),
            'email'      => (string) ($attributes['primary_email_address'] ?? ''),
        ], static fn (string $v): bool => $v !== '');
    }

    /**
     * Pick the primary (else first active) MDP address and map it to billing
     * keys. No primary flag and no active address -> empty.
     *
     * @param list<array<string,mixed>> $addresses Raw JSON:API address resources.
     *
     * @return array<string,string>
     */
    private function primaryAddress(array $addresses): array
    {
        $active = array_values(array_filter($addresses, static fn ($a): bool =>
            is_array($a) && (($a['attributes']['active'] ?? true) !== false)
        ));
        if ($active === []) {
            return [];
        }

        $picked = null;
        foreach ($active as $address) {
            if (!empty($address['attributes']['primary'])) {
                $picked = $address;
                break;
            }
        }
        $picked ??= $active[0];

        $a = $picked['attributes'];

        return array_filter([
            'company'   => (string) ($a['company_name'] ?? ''),
            'address_1' => (string) ($a['address1'] ?? ''),
            'address_2' => (string) ($a['address2'] ?? ''),
            'city'      => (string) ($a['city'] ?? ''),
            'state'     => (string) ($a['state_name'] ?? ''),
            'postcode'  => (string) ($a['zip_code'] ?? ''),
            'country'   => (string) ($a['country_code'] ?? ''),
        ], static fn (string $v): bool => $v !== '');
    }

    /**
     * Resolve (creating if absent) the WP user for the MDP person UUID.
     * Mirrors ImportAdapter::resolveUserId / the memberships Import_Controller:
     * person UUID as login, names + email forwarded so the base helper does not
     * re-fetch the person.
     */
    private function resolveUserIdFromPerson(MemberData $data): int
    {
        $user = function_exists('get_user_by') ? get_user_by('login', $data->personUuid) : false;
        if ($user !== false && isset($user->ID)) {
            return (int) $user->ID;
        }

        if (!function_exists('wicket_create_wp_user_if_not_exist')) {
            return 0;
        }

        $id = wicket_create_wp_user_if_not_exist(
            $data->personUuid,
            $data->person['first_name'] ?? null,
            $data->person['last_name'] ?? null,
            $data->person['email'] ?? null
        );

        return $id === false ? 0 : (int) $id;
    }

    /**
     * Set the (filterable) payment method on the order.
     *
     * @param object $order
     */
    private function applyPaymentMethod(object $order): void
    {
        $method = (string) apply_filters('wicket_import_order_payment_method', self::DEFAULT_PAYMENT_METHOD);
        if (method_exists($order, 'set_payment_method')) {
            $order->set_payment_method($method);
        }
    }
}
