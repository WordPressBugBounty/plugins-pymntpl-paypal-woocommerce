<?php


namespace PaymentPlugins\WooCommerce\PPCP;


use PaymentPlugins\PayPalSDK\Address;
use PaymentPlugins\WooCommerce\PPCP\Utilities\NumberUtil;

class Utils {

	static $_last_address_field_error = [];

	/**
	 * @param int $len
	 *
	 * @return string
	 */
	public static function random_string( $len = 64 ) {
		$chars  = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
		$max    = strlen( $chars ) - 1;
		$string = '';
		for ( $i = 0; $i < $len; $i ++ ) {
			$string .= $chars[ wp_rand( 0, $max ) ];
		}

		return $string;
	}

	public static function is_order_review() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return ! empty( $_GET['_ppcp_order_review'] );
	}

	/**
	 * Returns the payment method ID from the order review URL.
	 *
	 * @since 2.0.31
	 * @return string
	 */
	public static function get_order_review_payment_method() {
		if ( ! self::is_order_review() ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$data = json_decode( base64_decode( rawurldecode( wc_clean( wp_unslash( $_GET['_ppcp_order_review'] ) ) ) ), true );

		return is_array( $data ) && isset( $data['payment_method'] ) ? (string) $data['payment_method'] : '';
	}

	/**
	 * Validates the address for the given country
	 *
	 * @param $address
	 * @param $country
	 */
	public static function is_valid_address( $address, $type = 'billing' ) {
		$type .= '_';
		if ( ! $address ) {
			return false;
		} elseif ( $address instanceof Address ) {
			$mappings = self::get_address_mappings( true );
			$country  = $address->getCountryCode();
		} else {
			$args     = self::get_address_mappings();
			$mappings = array_combine( \array_keys( $args ), array_values( array_keys( $args ) ) );
			$country  = $address['country'];
		}
		$fields = WC()->countries->get_address_fields( $country, $type );
		/**
		 * Country must be required, regardless of site settings. Some sites set billing country to
		 * false for example which can allow this validation to pass. We set country required to true
		 * to avoid this.
		 */
		$fields[ $type . 'country' ]['required'] = true;

		foreach ( $mappings as $key => $key2 ) {
			$value = isset( $address[ $key ] ) ? $address[ $key ] : '';
			$key2  = $type . $key2;
			if ( isset( $fields[ $key2 ] ) && $fields[ $key2 ]['required'] ) {
				if ( ! \is_string( $value ) || ! strlen( $value ) ) {
					self::$_last_address_field_error = [
						'field_key' => $key2,
						'value'     => $value,
						'required'  => $fields[ $key2 ]['required']
					];

					return false;
				}
				if ( $key2 === $type . 'country' ) {
					// make sure the country value maps to an actual country
					$countries = WC()->countries->get_countries();
					if ( ! isset( $countries[ $value ] ) ) {
						self::$_last_address_field_error = [
							'field_key' => $key2,
							'value'     => $value,
							'required'  => true
						];

						return false;
					}
				}
			}
		}

		return true;
	}

	public static function get_last_address_field_error() {
		return self::$_last_address_field_error;
	}

	public static function get_address_mappings( $reverse = false ) {
		if ( $reverse ) {
			return array_flip( Constants::ADDRESS_MAPPINGS );
		}

		return Constants::ADDRESS_MAPPINGS;
	}

	/**
	 * @param \WC_Customer $customer
	 * @param string       $prefix
	 *
	 * @return string
	 */
	public static function get_name_from_customer( $customer, $prefix = 'billing' ) {
		return sprintf( '%s %s', $customer->{"get_{$prefix}_first_name"}(), $customer->{"get_{$prefix}_last_name"}() );
	}

	public static function get_name_from_order( $order ) {
		return sprintf( '%s %s', $order->get_shipping_first_name(), $order->get_shipping_last_name() );
	}

	/**
	 * @param \WC_Product $product
	 *
	 * @return string[]
	 */
	public static function get_product_data( $product ) {
		return [
			'id'            => $product->get_id(),
			'needsShipping' => $product->needs_shipping(),
			'total'         => NumberUtil::round( $product->get_price() ),
			'price'         => NumberUtil::round( wc_get_price_to_display( $product ) ),
			'currency'      => get_woocommerce_currency()
		];
	}

	/**
	 * @param \WC_Cart $cart
	 *
	 * @return array
	 */
	public static function get_cart_data( $cart ) {
		return [
			'total'         => NumberUtil::round( $cart->get_total( 'float' ), 2 ),
			'needsShipping' => $cart->needs_shipping(),
			'isEmpty'       => $cart->is_empty(),
			'currency'      => get_woocommerce_currency()
		];
	}

	/**
	 * @param \WC_Order $order
	 *
	 * @return array
	 */
	public static function get_order_data( $order ) {
		return [
			'order_id'  => $order->get_id(),
			'order_key' => $order->get_order_key(),
			'currency'  => $$order->get_currency()
		];
	}

	public static function get_order_from_query_vars() {
		global $wp;
		$order = null;
		if ( isset( $wp->query_vars['order-pay'] ) ) {
			$order = wc_get_order( absint( $wp->query_vars['order-pay'] ) );
		}

		return $order;
	}

	/**
	 * A stateless proof that a payment token ID was minted by VaultPaymentTokensRoute for the
	 * request that's now submitting it, rather than merely supplied by the client.
	 *
	 * Deliberately not wp_create_nonce()/wp_verify_nonce(): those tie the result to the current
	 * user/session identity (uid + wp_get_session_token()), which breaks whenever that identity
	 * can legitimately change between mint and verify - e.g. a guest becoming a logged-in
	 * account mid-checkout (WooCommerce Subscriptions auto-creates an account for guests
	 * purchasing a subscription). This is a pure function of the token ID and the site's own
	 * secret salt, so it doesn't depend on any session/identity state at all.
	 *
	 * Uses HMAC-SHA256 directly rather than wp_hash() (which is HMAC-MD5) - there's no reason to
	 * keep MD5 anywhere in this computation when a stronger algorithm costs nothing extra.
	 *
	 * @param string $payment_token_id
	 *
	 * @return string
	 */
	public static function get_payment_token_hash( $payment_token_id ) {
		return hash_hmac( 'sha256', 'ppcp_payment_token_' . $payment_token_id, wp_salt( 'nonce' ) );
	}

	/**
	 * Verifies a submitted proof value against what get_payment_token_hash() would have minted
	 * for the given payment token ID.
	 *
	 * @param string $payment_token_id
	 * @param string $submitted_hash
	 *
	 * @return bool
	 */
	public static function verify_payment_token_hash( $payment_token_id, $submitted_hash ) {
		return hash_equals( self::get_payment_token_hash( $payment_token_id ), (string) $submitted_hash );
	}

	public static function parse_shipping_option( $id ) {
		preg_match( Constants::SHIPPING_OPTION_REGEX, $id, $matches );
		if ( $matches && isset( $matches[1], $matches[2] ) ) {
			return [ $matches[1], $matches[2] ];
		}

		return null;
	}

	public static function get_queried_product_id() {
		global $product;
		if ( ! $product || \is_string( $product ) ) {
			$object = get_queried_object();
			if ( $object && $object instanceof \WP_Post ) {
				if ( $object->post_type === 'page' ) {
					$content = $object->post_content;
					if ( $content && \has_shortcode( $content, 'product_page' ) ) {
						// find the product ID
						preg_match( '/(?<=\[product_page)\s+id=\"?([\d]+)\"?/', $content, $matches );
						if ( $matches ) {
							return $matches[1];
						}
					}
				}

				return $object->ID;
			}
		}
		if ( $product instanceof \WP_Post ) {
			return $product->ID;
		}

		return $product;
	}

	/**
	 * @param $state
	 * @param $country
	 *
	 * @since 1.0.53
	 * @return int|mixed|string
	 */
	public static function normalize_address_state( $state, $country ) {
		$countries = WC()->countries ? WC()->countries : null;
		if ( $country && $state && $countries ) {
			$states = $countries->get_states( $country );
			if ( ! empty( $states ) && is_array( $states ) && ! isset( $states[ $state ] ) ) {
				$state_keys = array_flip( array_map( 'strtoupper', $states ) );
				if ( isset( $state_keys[ strtoupper( $state ) ] ) ) {
					$state = $state_keys[ strtoupper( $state ) ];
				}
			}
		}

		return $state;
	}

}