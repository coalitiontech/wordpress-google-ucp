<?php
/**
 * Prices, tax, shipping and coupons from WooCommerce's own engines.
 *
 * Each calculation runs in a throwaway, in-memory WC_Cart with a memory-only session and
 * customer, so WooCommerce applies the store's real rules: tax classes, compound and shipping
 * tax, shipping zones and methods (flat rate formulas, shipping classes, free-shipping minimums),
 * coupon restrictions, and stock/quantity limits. Nothing is written to the database and no
 * cookie is sent. Any cart, session or customer already loaded is restored afterwards.
 *
 * Amounts are returned in ISO 4217 minor units, tax-exclusive, with tax as a separate line:
 * subtotal - discount + fulfillment + fee + tax = total (= the amount that is charged).
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

final class CartCalculator {

	/**
	 * Calculate a checkout.
	 *
	 * @param array         $line_items  Internal line items (id, product_id, quantity).
	 * @param array|null    $destination UCP postal address, or null.
	 * @param array         $codes       Discount codes.
	 * @param mixed         $selected    Selected fulfillment option id (WooCommerce rate id).
	 * @param string        $email       Buyer email (for coupon email restrictions).
	 * @param callable|null $on_cart  Called with ( \WC_Cart $cart, array $keys, ?string $selected )
	 *                                while the calculated cart is still live (keys: line id => cart
	 *                                item key; selected: the shipping rate id used), e.g. to build the
	 *                                order from exactly this calculation.
	 * @return array{
	 *   lines: array<string, array{unit_price: int, subtotal: int}>,
	 *   line_problems: array<string, string>,
	 *   line_limits: array<string, int>,
	 *   needs_shipping: bool,
	 *   options: array<int, array{id: string, title: string, description: string, amount: int}>,
	 *   selected: string|null,
	 *   applied: array<int, array{code: string, title: string, amount: int}>,
	 *   messages: array<int, array>,
	 *   amounts: array{subtotal: int, discount: int, fulfillment: int, fee: int, tax: int, total: int}
	 * }
	 */
	public static function calculate( array $line_items, ?array $destination, array $codes, $selected, string $email = '', ?callable $on_cart = null ): array {
		// Cart and notice functions are only loaded on the front end by default.
		$wc_includes = WC()->plugin_path() . '/includes/';
		include_once $wc_includes . 'wc-cart-functions.php';
		include_once $wc_includes . 'wc-notice-functions.php';

		$wc       = WC();
		$previous = [ $wc->session, $wc->customer, $wc->cart ];
		// Other plugins' hooks run during the calculation (add to cart, totals). No cart may save
		// itself to a session, set cart cookies or write a logged-in user's persistent cart while
		// it runs: the hooks of every WC_Cart_Session are taken off (the real cart's, when one is
		// loaded, are put back afterwards; the throwaway cart's never run).
		$detached = self::detach_cart_session_hooks();

		$wc->session  = new MemorySession();
		$wc->customer = new \WC_Customer( 0, true );
		$wc->cart     = new \WC_Cart();
		$cart         = $wc->cart;
		self::detach_cart_session_hooks();

		try {
			return self::run( $cart, $line_items, $destination, $codes, is_string( $selected ) ? $selected : null, $email, $on_cart );
		} finally {
			if ( function_exists( 'wc_clear_notices' ) ) {
				wc_clear_notices();
			}
			self::unhook( $cart );
			foreach ( $detached as [ $hook, $function, $priority, $accepted_args ] ) {
				add_action( $hook, $function, $priority, $accepted_args );
			}
			[ $wc->session, $wc->customer, $wc->cart ] = $previous;
		}
	}

	/**
	 * Whether the store ships to a country: the "Allowed countries" setting (Checkout tab), or
	 * WooCommerce's shipping countries when it is empty.
	 *
	 * @param string $country ISO 3166-1 alpha-2 code.
	 * @return bool
	 */
	public static function country_allowed( string $country ): bool {
		$allowed = array_map( 'strval', (array) Options::value( 'allowed_countries' ) );
		if ( empty( $allowed ) ) {
			$allowed = array_keys( WC()->countries->get_shipping_countries() );
		}
		return in_array( strtoupper( $country ), $allowed, true );
	}

	/**
	 * The calculation itself (cart already isolated).
	 *
	 * @param \WC_Cart      $cart        Throwaway cart.
	 * @param array         $line_items  Internal line items.
	 * @param array|null    $destination UCP postal address.
	 * @param array         $codes       Discount codes.
	 * @param string|null   $selected    Selected rate id.
	 * @param string        $email       Buyer email.
	 * @param callable|null $on_cart   See calculate().
	 * @return array
	 */
	private static function run( \WC_Cart $cart, array $line_items, ?array $destination, array $codes, ?string $selected, string $email, ?callable $on_cart = null ): array {
		$customer = WC()->customer;
		if ( is_array( $destination ) && ! empty( $destination['address_country'] ) ) {
			$country  = (string) $destination['address_country'];
			$state    = (string) ( $destination['address_region'] ?? '' );
			$postcode = (string) ( $destination['postal_code'] ?? '' );
			$city     = (string) ( $destination['address_locality'] ?? '' );
			$customer->set_shipping_location( $country, $state, $postcode, $city );
			$customer->set_billing_location( $country, $state, $postcode, $city );
			$customer->set_shipping_address_1( (string) ( $destination['street_address'] ?? '' ) );
		}
		if ( '' !== $email ) {
			$customer->set_billing_email( $email );
		}

		// Items. add_to_cart() applies WooCommerce's purchasable, stock and quantity rules.
		$keys     = [];
		$problems = [];
		$limits   = [];
		foreach ( $line_items as $item ) {
			$product = wc_get_product( (int) $item['product_id'] );
			if ( ! $product ) {
				$problems[ $item['id'] ] = 'item_unavailable';
				continue;
			}
			// More than can be bought at once while the item is in stock (stock left, sold
			// individually): the buyer can lower the quantity. Checked first, because WooCommerce
			// silently caps a sold-individually item at 1 instead of refusing it.
			$max = (int) $product->get_max_purchase_quantity();
			if ( $product->is_purchasable() && $product->is_in_stock() && $max > 0 && (int) $item['quantity'] > $max ) {
				$problems[ $item['id'] ] = 'quantity_invalid_limit_exceeded';
				$limits[ $item['id'] ]   = $max;
				continue;
			}
			wc_clear_notices();
			if ( $product instanceof \WC_Product_Variation ) {
				$key = $cart->add_to_cart( $product->get_parent_id(), (int) $item['quantity'], $product->get_id(), $product->get_variation_attributes() );
			} else {
				$key = $cart->add_to_cart( $product->get_id(), (int) $item['quantity'] );
			}
			if ( false === $key ) {
				// Not enough stock for the quantity, or not purchasable (e.g. no price).
				$problems[ $item['id'] ] = $product->is_purchasable() ? 'out_of_stock' : 'item_unavailable';
				continue;
			}
			$keys[ $item['id'] ] = $key;
		}

		// Discount codes: validate with WooCommerce, report rejected codes as UCP warnings.
		$messages = [];
		foreach ( array_values( $codes ) as $index => $code ) {
			$coupon   = new \WC_Coupon( $code );
			$validity = ( new \WC_Discounts( $cart ) )->is_coupon_valid( $coupon );
			if ( true !== $validity || ! $cart->apply_coupon( $code ) ) {
				$messages[] = [
					'type'    => 'warning',
					'code'    => self::coupon_message_code( $coupon, $cart ),
					'path'    => sprintf( '$.discounts.codes[%d]', $index ),
					'content' => is_wp_error( $validity )
						? html_entity_decode( wp_strip_all_tags( $validity->get_error_message() ), ENT_QUOTES )
						/* translators: %s: discount code. */
						: sprintf( __( "Code '%s' can't be applied.", 'coalition-google-ucp' ), $code ),
				];
			}
			wc_clear_notices();
		}

		// Google's tax-inclusive pricing for checkout sessions, when WooCommerce prices are entered
		// with tax: the subtotal (and every other part) includes tax and there is no tax line.
		// Line prices and shipping options include tax too, so the checkout adds up the way the
		// buyer sees it and matches the order entity (OrderEntity::totals).
		// Source: https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api (Tax-inclusive pricing).
		$inclusive = wc_tax_enabled() && wc_prices_include_tax();

		// Shipping: real rates for the destination; the chosen rate drives the totals.
		$needs_shipping = $cart->needs_shipping();
		$options        = [];
		$has_address    = is_array( $destination ) && ! empty( $destination['address_country'] ) && ! empty( $destination['postal_code'] );
		if ( $needs_shipping && $has_address && ! self::country_allowed( (string) $destination['address_country'] ) ) {
			$selected   = null;
			$messages[] = UcpMessages::error(
				'address_undeliverable',
				__( "We can't ship to this country.", 'coalition-google-ucp' ),
				UcpMessages::SEVERITY_RECOVERABLE,
				'$.fulfillment.methods[0].destinations[0].address_country'
			);
		} elseif ( $needs_shipping && $has_address ) {
			$cart->calculate_totals();
			foreach ( WC()->shipping()->get_packages() as $package ) {
				foreach ( $package['rates'] ?? [] as $rate ) {
					// Each rate is a WC_Shipping_Rate.
					$options[] = [
						'id'          => (string) $rate->get_id(),
						'title'       => wp_strip_all_tags( (string) $rate->get_label() ),
						'description' => '',
						'amount'      => Money::to_minor( (float) $rate->get_cost() + ( $inclusive ? array_sum( array_map( 'floatval', (array) $rate->get_taxes() ) ) : 0.0 ) ),
					];
				}
				break; // One package (no multi-group support).
			}
			$ids = array_column( $options, 'id' );
			if ( ! in_array( $selected, $ids, true ) ) {
				$selected = $ids[0] ?? null;
			}
			if ( null !== $selected ) {
				// WooCommerce keeps a chosen rate only while the package's rate list is unchanged
				// (previous_shipping_methods, shipping_method_counts); the throwaway cart's session
				// clears both after each calculation, which made it fall back to the first rate.
				WC()->session->set( 'chosen_shipping_methods', [ $selected ] );
				WC()->session->set( 'previous_shipping_methods', [ $ids ] );
				WC()->session->set( 'shipping_method_counts', [ count( $ids ) ] );
			}
			if ( empty( $options ) ) {
				$messages[] = UcpMessages::error(
					'address_undeliverable',
					__( "We can't ship to this address.", 'coalition-google-ucp' ),
					UcpMessages::SEVERITY_RECOVERABLE,
					'$.fulfillment.methods[0].destinations[0]'
				);
			}
		} else {
			$selected = null;
		}

		$cart->calculate_totals();

		// Line prices from the cart (with tax in a tax-inclusive store).
		$lines    = [];
		$contents = $cart->get_cart();
		foreach ( $keys as $line_id => $key ) {
			$entry = $contents[ $key ] ?? null;
			if ( null === $entry ) {
				continue;
			}
			$qty               = max( 1, (int) $entry['quantity'] );
			$line_subtotal     = Money::to_minor( (float) $entry['line_subtotal'] + ( $inclusive ? (float) $entry['line_subtotal_tax'] : 0.0 ) );
			$lines[ $line_id ] = [
				'unit_price' => (int) round( $line_subtotal / $qty ),
				'subtotal'   => $line_subtotal,
			];
		}

		// WooCommerce lowercases coupon codes; echo each code as the platform sent it.
		$sent = [];
		foreach ( $codes as $sent_code ) {
			$sent[ wc_format_coupon_code( wc_strtolower( (string) $sent_code ) ) ] = (string) $sent_code;
		}
		$applied = [];
		foreach ( $cart->get_applied_coupons() as $code ) {
			$applied[] = [
				'code'   => $sent[ (string) $code ] ?? (string) $code,
				/* translators: %s: discount code. */
				'title'  => sprintf( __( 'Discount (%s)', 'coalition-google-ucp' ), $sent[ (string) $code ] ?? (string) $code ),
				'amount' => Money::to_minor( (float) $cart->get_coupon_discount_amount( $code, ! $inclusive ) ),
			];
		}

		$with_tax = static fn( float $amount, float $tax ): int => Money::to_minor( $amount + ( $inclusive ? $tax : 0.0 ) );
		$subtotal = $with_tax( (float) $cart->get_subtotal(), (float) $cart->get_subtotal_tax() );
		$discount = $with_tax( (float) $cart->get_discount_total(), (float) $cart->get_discount_tax() );
		$shipping = $with_tax( (float) $cart->get_shipping_total(), (float) $cart->get_shipping_tax() );
		$fee      = $with_tax( (float) $cart->get_fee_total(), (float) $cart->get_fee_tax() );
		$total    = Money::to_minor( (float) $cart->get_total( 'edit' ) );
		if ( $inclusive ) {
			// No tax line: per-part rounding goes to the subtotal so the parts add up to the total.
			$subtotal = $total - ( $shipping + $fee - $discount );
			$tax      = 0;
		} else {
			// Tax line absorbs per-line rounding so the parts always add up to the charged total.
			$tax = $total - ( $subtotal - $discount + $shipping + $fee );
		}

		if ( null !== $on_cart ) {
			// WooCommerce clears chosen_shipping_methods from the session after the totals are
			// calculated (WC_Cart_Session), so the rate used is passed explicitly.
			$on_cart( $cart, $keys, $selected );
		}

		return [
			'lines'          => $lines,
			'line_problems'  => $problems,
			'line_limits'    => $limits,
			'needs_shipping' => $needs_shipping,
			'options'        => $options,
			'selected'       => $selected,
			'applied'        => $applied,
			'messages'       => $messages,
			'amounts'        => [
				'subtotal'    => $subtotal,
				'discount'    => $discount,
				'fulfillment' => $shipping,
				'fee'         => $fee,
				'tax'         => $tax,
				'total'       => $total,
				// Every part includes tax and there is no tax line (Checkout::totals).
				'tax_inclusive' => $inclusive,
			],
		];
	}

	/**
	 * UCP message code for a rejected coupon.
	 * https://ucp.dev/2026-04-08/specification/discount/
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @param \WC_Cart   $cart   Cart.
	 * @return string
	 */
	private static function coupon_message_code( \WC_Coupon $coupon, \WC_Cart $cart ): string {
		if ( ! $coupon->get_id() ) {
			return 'discount_code_invalid';
		}
		$expires = $coupon->get_date_expires();
		if ( $expires && $expires->getTimestamp() < time() ) {
			return 'discount_code_expired';
		}
		if ( $cart->has_discount( $coupon->get_code() ) ) {
			return 'discount_code_already_applied';
		}
		if ( $coupon->get_individual_use() || array_filter( $cart->get_coupons(), static fn( $applied ) => $applied->get_individual_use() ) ) {
			return 'discount_code_combination_disallowed';
		}
		return 'discount_code_invalid';
	}

	/**
	 * Take the hooks of every WC_Cart_Session off and return them. A cart session hooks itself
	 * into wp_loaded, shutdown (cart cookies), woocommerce_add_to_cart (cookies, persistent
	 * cart), woocommerce_after_calculate_totals (session) and more. Left in place during the
	 * calculation they save carts and set cookies; the throwaway cart's, left in place after
	 * it, run on the restored (null on REST requests) WC()->cart: a fatal error after the
	 * response.
	 *
	 * @return array<int, array{0: string, 1: callable, 2: int, 3: int}> Hook, callback, priority, accepted args.
	 */
	private static function detach_cart_session_hooks(): array {
		global $wp_filter;
		$detached = [];
		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && $function[0] instanceof \WC_Cart_Session ) {
						$detached[] = [ (string) $hook, $function, (int) $priority, (int) $callback['accepted_args'] ];
					}
				}
			}
		}
		foreach ( $detached as [ $hook, $function, $priority ] ) {
			remove_action( $hook, $function, $priority );
		}
		return $detached;
	}

	/**
	 * Remove the hooks a WC_Cart registers on construction, so the throwaway cart is not
	 * recalculated by later events in the same request.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	private static function unhook( \WC_Cart $cart ): void {
		self::detach_cart_session_hooks(); // Any the calculation added.

		foreach ( [ 'woocommerce_add_to_cart', 'woocommerce_applied_coupon', 'woocommerce_removed_coupon', 'woocommerce_cart_item_removed', 'woocommerce_cart_item_restored' ] as $hook ) {
			remove_action( $hook, [ $cart, 'calculate_totals' ], 20 );
		}
		remove_action( 'woocommerce_check_cart_items', [ $cart, 'check_cart_items' ], 1 );
		remove_action( 'woocommerce_check_cart_items', [ $cart, 'check_cart_coupons' ], 1 );
		remove_action( 'woocommerce_after_checkout_validation', [ $cart, 'check_customer_coupons' ], 1 );
	}
}
