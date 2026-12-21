<?php
/**
 * Snippet Name: PixelYourSite Free – WooCommerce Purchase Event Only Once per Order
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/pixelyoursite-purchase-once/snippet.php
 * License:      GPL-2.0-or-later
 *
 * PixelYourSite Free sends the purchase event again (Meta Pixel and Conversions API "Purchase", GA4 "purchase")
 * every time the order-received ("thank you") page is reloaded, with the same order number, so the same order can
 * be counted several times. Its "Fire the event only once for each order" switch only works in PixelYourSite PRO.
 *
 * This snippet drops the repeated purchase event in PixelYourSite's own pys_validate_pixel_event filter, for every
 * pixel, browser and server copy alike. Other events (PageView, ViewContent …) and WooCommerce are not touched.
 * It never changes PixelYourSite's settings: switching "woo_purchase_enabled" off in memory would be saved by any
 * settings save later in the same request and silently stop purchase tracking for every order.
 *
 * The purchase event is dropped when
 *   1. the order was already measured before this request: PixelYourSite's own order flag
 *      (_pys_purchase_event_fired) is read on `wp`, before PixelYourSite sets it for the current request, so
 *      orders placed before the snippet was installed are covered too;
 *   2. another request for the same order claimed it first: one option per order (wcppo_purchase_<order ID>,
 *      not autoloaded) is created with add_option(); the unique option_name makes this atomic, so of several
 *      simultaneous loads exactly one sends the event. The option is deleted when the order is deleted
 *      permanently (moving it to the Trash keeps it, so a restored order is not measured again).
 *
 * Test with a new order each time: an order's thank-you page measures once. If a PixelYourSite update renames the
 * filter or the event, the snippet stops having an effect and the old behaviour returns (never worse); reload a
 * test order's thank-you page after updating PixelYourSite.
 *
 * Tested with PixelYourSite Free 11.4.9.1 (see tests/e2e/test_pys_purchase_once.py).
 * Usage: paste into WPCode / Code Snippets (PHP Snippet, Run Everywhere: the clean-up runs in the admin) and keep
 * it active. Run only one snippet of this kind.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WCPPO_LOADED' ) ) {
	define( 'WCPPO_LOADED', '1.0.0' );

	new class() {
		private const PYS_FLAG     = '_pys_purchase_event_fired';
		private const CLAIM_PREFIX = 'wcppo_purchase_';

		/** @var array<int,bool> Orders whose purchase was measured before the current request. */
		private array $measured = array();

		/** @var array<int,bool> Order ID => may the purchase go out in this request (same answer for every pixel). */
		private array $allow = array();

		public function __construct() {
			add_action( 'wp', array( $this, 'remember' ), 20 );
			// Last: only claim the order when no other filter dropped the event.
			add_filter( 'pys_validate_pixel_event', array( $this, 'filter' ), PHP_INT_MAX, 2 );
			add_action( 'woocommerce_delete_order', array( $this, 'forget' ) );
		}

		// PixelYourSite writes its own flag while it builds the events (wp_enqueue_scripts), so read it before that.
		public function remember(): void {
			if ( ! function_exists( 'PixelYourSite\wooGetOrderIdFromRequest' ) || ! function_exists( 'wc_get_order' ) ) {
				return;
			}
			$pys     = function_exists( 'PixelYourSite\PYS' ) ? \PixelYourSite\PYS() : null;
			$receipt = ( $pys && is_callable( array( $pys, 'woo_is_order_received_page' ) ) )
				? (bool) $pys->woo_is_order_received_page()
				: ( function_exists( 'is_order_received_page' ) && is_order_received_page() );
			if ( ! $receipt ) {
				return;
			}
			$order_id = (int) \PixelYourSite\wooGetOrderIdFromRequest();
			$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
			if ( $order instanceof WC_Order && $order->get_meta( self::PYS_FLAG, true ) ) {
				$this->measured[ $order_id ] = true;
			}
		}

		public function filter( $valid, $event ) {
			if ( ! $valid || ! is_object( $event ) || ! method_exists( $event, 'getId' ) || 'woo_purchase' !== $event->getId() ) {
				return $valid;
			}
			$order_id = ( is_array( $event->args ?? null ) && isset( $event->args['order_id'] ) ) ? (int) $event->args['order_id'] : 0;
			if ( $order_id < 1 && function_exists( 'PixelYourSite\wooGetOrderIdFromRequest' ) ) {
				$order_id = (int) \PixelYourSite\wooGetOrderIdFromRequest();
			}
			if ( $order_id < 1 ) {
				return $valid;
			}
			if ( ! isset( $this->allow[ $order_id ] ) ) {
				// With a constant value add_option() is atomic: of simultaneous requests only one creates the row.
				$this->allow[ $order_id ] = ! isset( $this->measured[ $order_id ] )
					&& add_option( self::CLAIM_PREFIX . $order_id, '1', '', false );
			}
			return $this->allow[ $order_id ];
		}

		public function forget( $order_id ): void {
			if ( (int) $order_id > 0 ) {
				delete_option( self::CLAIM_PREFIX . (int) $order_id );
			}
		}
	};
}
