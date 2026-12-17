<?php

namespace PaymentPlugins\WooCommerce\PPCP\Rest\Routes;

use PaymentPlugins\PayPalSDK\OrderApplicationContext;
use PaymentPlugins\PayPalSDK\PurchaseUnit;
use PaymentPlugins\WooCommerce\PPCP\Constants;
use PaymentPlugins\WooCommerce\PPCP\Factories\CoreFactories;
use PaymentPlugins\WooCommerce\PPCP\Logger;
use PaymentPlugins\WooCommerce\PPCP\Rest\Validators\RouteValidator;
use PaymentPlugins\WooCommerce\PPCP\Utilities\OrderFilterUtil;
use PaymentPlugins\WooCommerce\PPCP\Utils;
use PaymentPlugins\WooCommerce\PPCP\WPPayPalClient;

/**
 * Route that handles PayPal order creation requests from the WC pay for order page.
 */
class OrderPay extends AbstractRoute {

	private $factories;

	private $client;

	private $logger;

	/**
	 * @var \PaymentPlugins\WooCommerce\PPCP\Rest\Validators\RouteValidator
	 */
	private $validator;

	public function __construct( CoreFactories $factories, WPPayPalClient $client, Logger $logger ) {
		$this->factories = $factories;
		$this->client    = $client;
		$this->logger    = $logger;
		$this->validator = new RouteValidator();
	}

	public function get_path() {
		return 'order/pay';
	}

	public function get_routes() {
		return [
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ $this, 'handle_request' ],
				'args'     => [
					'payment_method' => [
						'required'          => true,
						'validate_callback' => [ $this->validator, 'validate_payment_method' ]
					],
					'order_id'       => [
						'required' => true
					]
				]
			]
		];
	}

	/**
	 * @param \WP_REST_Request $request
	 *
	 * @return string|void
	 * @throws \Exception
	 * @todo add purchase unit shipping address
	 */
	public function handle_post_request( \WP_REST_Request $request ) {
		$paypal_order = null;
		try {
			$order = wc_get_order( absint( $request['order_id'] ) );
			if ( ! $order ) {
				throw new \Exception( __( 'Invalid order Id.', 'pymntpl-paypal-woocommerce' ) );
			}
			$order_key = $request['order_key'];
			if ( ! is_string( $order_key ) || ! hash_equals( $order->get_order_key(), $order_key ) ) {
				throw new \Exception( __( 'Invalid order key provided.', 'pymntpl-paypal-woocommerce' ) );
			}
			$payment_gateways = WC()->payment_gateways()->payment_gateways();
			/**
			 * @var \PaymentPlugins\WooCommerce\PPCP\Payments\Gateways\AbstractGateway $payment_method
			 */
			$payment_method = $payment_gateways[ $request['payment_method'] ] ?? null;

			if ( ! $payment_method ) {
				throw new \Exception( __( 'Invalid payment method ID.', 'pymntpl-paypal-woocommerce' ) );
			}

			$payment_method->set_save_payment_method( ! empty( $request["{$payment_method->id}_save_payment"] ) );

			$intent       = $payment_method->get_option( 'intent' );
			$paypal_order = $this->factories->initialize( $order, $payment_method )->order->from_order( $intent );
			$paypal_order->setPaymentSource( $this->factories->paymentSource->from_checkout() );

			do_action( 'wc_ppcp_get_order_from_order_pay', $paypal_order, $order, $payment_method );

			/**
			 * @var PurchaseUnit $purchase_unit
			 */
			$purchase_unit = $paypal_order->getPurchaseUnits()->get( 0 );
			if ( ! $purchase_unit->getAmount()->amountEqualsBreakdown() ) {
				unset( $purchase_unit->getAmount()->breakdown );
				unset( $purchase_unit->items );
			}
			if ( $purchase_unit->getShipping() ) {
				if ( ! Utils::is_valid_address( $purchase_unit->getShipping()->getAddress(), 'shipping' ) ) {
					unset( $purchase_unit->shipping );
					$paypal_order->getPaymentSource()
					             ->getExperienceContext()
					             ->setShippingPreference( OrderApplicationContext::NO_SHIPPING );
				}
			}
			OrderFilterUtil::filter_order( $paypal_order );
			$result = $this->client->orderMode( $order )->orders->create( $paypal_order );
			if ( is_wp_error( $result ) ) {
				/**
				 * @var \WP_Error $result
				 */
				throw new \Exception( $result->get_error_message() );
			}

			// Bind the PayPal order to the WC order so PayPalOrderRoute can return it if the JS SDK's
			// actions.order.get() fails. Order meta is used instead of the session because a guest
			// paying from an email link may not have a persistent WC session.
			// save_meta_data() avoids firing the order update hooks on every PayPal button click.
			$order->update_meta_data( Constants::ORDER_ID, $result->id );
			$order->save_meta_data();

			return $result->id;
		} catch ( \Exception $e ) {
			$this->logger->error( sprintf( 'Error creating PayPal order. Msg:%s Params: %s', $e->getMessage(), $paypal_order ? print_r( $paypal_order->toArray(), true ) : 'N/A' ) );
			throw new \Exception( $e->getMessage(), 400 );
		}
	}

}