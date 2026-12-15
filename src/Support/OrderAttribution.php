<?php

declare(strict_types=1);

namespace WicketImporter\Support;

/**
 * WWID-3150: lockbox orders read as "Unknown" in Woo's Order Attribution
 * Origin column (orders list + edit-screen metabox). Woo derives that label
 * from the _wc_order_attribution_source_type order meta and renders "Unknown"
 * for unknown/empty types; without the meta the column has nothing to key on.
 *
 * This class owns the DATA contract only: OrderCreator stamps the source type
 * on every order it creates, SubscriptionCreator inherits it onto
 * subscriptions from the parent order (same shape as the _batch_id
 * inheritance). Order creation runs outside wp-admin, so core's own
 * admin-source stamping never fires and the meta would otherwise stay absent.
 *
 * The LABEL is client presentation and stays client-side: Woo resolves the
 * label through its wc_order_attribution_origin_label filter (a
 * placeholder-free label is used verbatim), so a client that wants "Lockbox"
 * maps this source type in its own theme. No product default label: clients
 * without one keep core's "Unknown" rendering.
 */
final class OrderAttribution
{
    /** Woo Order Attribution meta key for the source type (core-owned name). */
    public const META_KEY = '_wc_order_attribution_source_type';

    /** Custom source type stamped on everything the lockbox flow creates. */
    public const SOURCE_TYPE = 'lockbox';

    /** The filter Woo consults to turn (source_type, source) into a label. */
    public const LABEL_FILTER = 'wc_order_attribution_origin_label';

    /**
     * Stamps the lockbox attribution source type meta on an order or subscription.
     *
     * @param object $order Order or subscription instance; no-ops if update_meta_data() is absent.
     */
    public static function stamp(object $order): void
    {
        if (!method_exists($order, 'update_meta_data')) {
            return;
        }

        $order->update_meta_data(self::META_KEY, self::SOURCE_TYPE);
    }
}
