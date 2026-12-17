<?php

namespace PaymentPlugins\WooCommerce\PPCP;

use PaymentPlugins\PayPalSDK\PayPalClient;
use PaymentPlugins\WooCommerce\PPCP\Payments\PaymentGateways;

/**
 *
 */
class OrderApplicationUrlHandler {

	private $payment_gateways;

	public function __construct( PaymentGateways $payment_gateways ) {
		$this->payment_gateways = $payment_gateways;
	}

	public function initialize() {
		add_action( 'woocommerce_api_ppcp_checkout_return', [ $this, 'handle_checkout_return' ] );
		add_action( 'woocommerce_api_ppcp_order_return', [ $this, 'handle_order_return' ] );
	}

	public function handle_checkout_return() {
		try {
			check_ajax_referer( 'checkout-nonce', '_checkoutnonce' );
			$order_id = absint( WC()->session->get( 'order_awaiting_payment', 0 ) );
			if ( $order_id ) {
				$order           = wc_get_order( $order_id );
				$token           = isset( $_GET['token'] ) ? \wc_clean( wp_unslash( $_GET['token'] ) ) : null;
				$ba_token        = isset( $_GET['ba_token'] ) ? \wc_clean( wp_unslash( $_GET['ba_token'] ) ) : null;
				$setup_token_id  = isset( $_GET['approval_token_id'] ) ? \wc_clean( wp_unslash( $_GET['approval_token_id'] ) ) : null;
				$payment_gateway = $this->payment_gateways->get_gateway( $order->get_payment_method() );
				if ( ! $payment_gateway ) {
					throw new \Exception( __( 'Invalid payment method.', 'pymntpl-paypal-woocommerce' ) );
				}

				// Set the order ID so it can be retrieved
				$_POST["{$payment_gateway->id}_paypal_order_id"] = $token;
				$_POST["{$payment_gateway->id}_billing_token"]   = $ba_token;

				if ( $setup_token_id && $payment_gateway->supports( 'vault' ) ) {
					/**
					 * @var PaymentMethodController $payment_controller
					 */
					$payment_controller = wc_ppcp_get_container()->get( PaymentMethodController::class );
					$payment_token      = $payment_controller->create_payment_token_from_setup_token( $setup_token_id );
					if ( is_wp_error( $payment_token ) ) {
						throw new \Exception( sprintf( __( 'Error saving payment method. Reason: %s', 'pymntpl-paypal-woocommerce' ), $payment_token->get_error_message() ) );
					}
					$payment_gateway->set_payment_token_id( $payment_token->getId() );
				}

				$result = $payment_gateway->process_payment( $order_id );

				if ( isset( $result['result'] ) && $result['result'] === 'success' ) {
					$redirect = $result['redirect'];
				} else {
					$redirect = wc_get_checkout_url();
				}
				wp_safe_redirect( $redirect );
				exit;
			}
		} catch ( \Exception $e ) {
			wc_add_notice( $e->getMessage(), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}
	}

	public function handle_order_return() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$order_id          = isset( $_GET['order_id'] ) ? absint( \wc_clean( \wp_unslash( $_GET['order_id'] ) ) ) : null;
		$order_key         = $_GET['order_key'] ?? null;
		$payment_method_id = $_GET['payment_method'] ?? null;
		$token             = isset( $_GET['token'] ) ? \wc_clean( \wp_unslash( $_GET['token'] ) ) : null;
		$ba_token          = isset( $_GET['ba_token'] ) ? \wc_clean( \wp_unslash( $_GET['ba_token'] ) ) : null;
		$setup_token_id    = isset( $_GET['approval_token_id'] ) ? \wc_clean( wp_unslash( $_GET['approval_token_id'] ) ) : null;

		if ( $order_id && $order_key && $payment_method_id ) {
			$order = wc_get_order( $order_id );
			if ( $order && $order->key_is_valid( $order_key ) ) {
				/**
				 * Filters whether the order is processed when the customer returns from PayPal. Paid orders aren't processed,
				 * e.g. the customer reloads the return URL from their browser history.
				 *
				 * @param bool      $needs_payment
				 * @param \WC_Order $order
				 *
				 * @since 2.0.33
				 */
				if ( ! apply_filters( 'wc_ppcp_order_return_needs_payment', $order->needs_payment(), $order ) ) {
					wp_safe_redirect( $order->get_checkout_order_received_url() );
					exit;
				}

				$payment_gateway = $this->payment_gateways->get_gateway( $order->get_payment_method() );
				if ( ! $payment_gateway ) {
					return;
				}

				// The PayPal order id ($token) rides in the query string while the WooCommerce
				// order is nominated separately ($order_id/$order_key). key_is_valid() only proves
				// the caller owns that WooCommerce order - nothing here ties $token to it. Every
				// plugin flow that builds a ppcp_order_return URL creates the PayPal order from an
				// existing WooCommerce order (PurchaseUnitFactory::from_order(), which sets
				// custom_id to the WC order id), so a legitimate $token always carries
				// custom_id === $order->get_id(). Verify that before handing $token to the payment
				// handler, so a different buyer's PayPal order id can't be paired with the caller's
				// own order and captured against it (issue #15 / WPScan 47254).
				//
				// Billing agreement approvals (BillingAgreementTokenFactory, "Use Place Order Button")
				// also return here, and PayPal appends its own EC-... $token alongside our BA-... $ba_token.
				// The EC token is not a PayPal order this plugin created, so it has no custom_id and can't
				// pass the check below, and a gateway in billing agreement mode never reads it -
				// LegacyPaymentHandler::process_payment() creates a new PayPal order from the WooCommerce
				// order. Discard it rather than skip the check, otherwise appending a ba_token query arg
				// would let an unverified PayPal order id through to the payment handler. Gateways that
				// aren't in billing agreement mode still get the full check, ba_token or not.
				if ( $ba_token && $payment_gateway->supports( 'billing_agreement' ) ) {
					$token = null;
				}
				if ( $token ) {
					$paypal_order = $payment_gateway->payment_handler->client->orderMode( $order )->orders->retrieve( $token );
					if ( is_wp_error( $paypal_order ) ) {
						wc_add_notice( __( 'The PayPal order could not be verified. Please try again.', 'pymntpl-paypal-woocommerce' ), 'error' );
						wp_safe_redirect( $order->get_checkout_payment_url() );
						exit;
					}
					$custom_id = 0;
					foreach ( $paypal_order->getPurchaseUnits() as $purchase_unit ) {
						if ( $purchase_unit->getCustomId() ) {
							$custom_id = $purchase_unit->getCustomId();
							break;
						}
					}
					if ( (int) $custom_id !== (int) $order->get_id() ) {
						wc_add_notice( __( 'The PayPal order could not be matched to your order. Please try again.', 'pymntpl-paypal-woocommerce' ), 'error' );
						wp_safe_redirect( $order->get_checkout_payment_url() );
						exit;
					}
				}

				// Set the order ID so it can be retrieved
				$_POST["{$payment_gateway->id}_paypal_order_id"] = $token;
				$_POST["{$payment_gateway->id}_billing_token"]   = $ba_token;
				unset( $_POST[ 'wc-' . $payment_gateway->id . '-payment-token' ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

				if ( $setup_token_id && $payment_gateway->supports( 'vault' ) ) {
					/**
					 * @var PaymentMethodController $payment_controller
					 */
					$payment_controller = wc_ppcp_get_container()->get( PaymentMethodController::class );
					$payment_token      = $payment_controller->create_payment_token_from_setup_token( $setup_token_id );
					if ( is_wp_error( $payment_token ) ) {
						throw new \Exception( sprintf( __( 'Error saving payment method. Reason: %s', 'pymntpl-paypal-woocommerce' ), $payment_token->get_error_message() ) );
					}
					$payment_gateway->set_payment_token_id( $payment_token->getId() );
				}

				$result = $payment_gateway->process_payment( $order_id );

				if ( isset( $result['result'] ) && $result['result'] === 'success' ) {
					wp_safe_redirect( $result['redirect'] );
				} else {
					wp_safe_redirect( $order->get_checkout_payment_url() );
					exit;
				}
			}
		}
	}

}