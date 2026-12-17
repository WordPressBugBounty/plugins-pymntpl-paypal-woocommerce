<?php

namespace PaymentPlugins\WooCommerce\PPCP\Webhooks;

use PaymentPlugins\WooCommerce\PPCP\Constants;
use PaymentPlugins\WooCommerce\PPCP\Logger;
use PaymentPlugins\WooCommerce\PPCP\PaymentHandler;
use PaymentPlugins\WooCommerce\PPCP\PaymentMethodRegistry;
use PaymentPlugins\WooCommerce\PPCP\PaymentResult;
use PaymentPlugins\WooCommerce\PPCP\Payments\Gateways\AbstractGateway;
use PaymentPlugins\WooCommerce\PPCP\Utilities\PayPalFee;
use PaymentPlugins\WooCommerce\PPCP\Utilities\QueryUtil;
use PaymentPlugins\WooCommerce\PPCP\WPPayPalClient;

/**
 * Processes webhook events after a delay so the request that triggered them has finished
 * and saved its data before the webhook is processed.
 */
class DeferredWebhookHandler {

	const ACTION = 'wc_ppcp_process_deferred_webhook';

	private $client;

	private $payment_handler;

	private $logger;

	public function __construct( WPPayPalClient $client, PaymentHandler $payment_handler, Logger $logger ) {
		$this->client          = $client;
		$this->payment_handler = $payment_handler;
		$this->logger          = $logger;
	}

	public function initialize() {
		add_action( self::ACTION, [ $this, 'process' ], 10, 2 );
	}

	/**
	 * @param string $type The webhook event type.
	 * @param array  $args Event specific args, e.g. order_id, capture_id or refund_id.
	 */
	public function schedule( $type, $args = [] ) {
		$queue = method_exists( WC(), 'queue' ) ? WC()->queue() : null;
		if ( ! $queue || ! method_exists( $queue, 'schedule_single' ) ) {
			$this->logger->error( sprintf( 'Webhook event %1$s was not processed. WooCommerce queue is not available. Args: %2$s', $type, wp_json_encode( $args ) ), 'webhook' );

			return;
		}
		/**
		 * Filters the number of seconds a webhook event is deferred before it's processed.
		 *
		 * @param int    $delay The delay in seconds.
		 * @param string $type  The webhook event type.
		 * @param array  $args  Event specific args.
		 *
		 * @since 2.0.31
		 */
		$delay = absint( apply_filters( 'wc_ppcp_deferred_webhook_delay', MINUTE_IN_SECONDS, $type, $args ) );

		$queue->schedule_single( time() + $delay, self::ACTION, [
			'type' => $type,
			'args' => $args
		], 'wc-ppcp' );

		$this->logger->info( sprintf( 'Webhook event %1$s deferred %2$s seconds. Args: %3$s', $type, $delay, wp_json_encode( $args ) ), 'webhook' );
	}

	/**
	 * @param string $type
	 * @param array  $args
	 *
	 * @throws \Exception
	 */
	public function process( $type, $args = [] ) {
		try {
			switch ( $type ) {
				case 'PAYMENT.CAPTURE.COMPLETED':
					$order = $this->get_order( $args );
					if ( $order ) {
						$this->process_capture_completed( $order, $args['capture_id'] ?? '', $args['paypal_order_id'] ?? '' );
					}
					break;
				case 'PAYMENT.CAPTURE.DENIED':
					$order = $this->get_order( $args );
					if ( $order ) {
						$this->process_capture_denied( $order, $args['capture_id'] ?? '' );
					}
					break;
				case 'PAYMENT.CAPTURE.REFUNDED':
					$order = $this->get_order( $args );
					if ( $order ) {
						$this->process_refund( $order, $args['refund_id'] ?? '' );
					}
					break;
			}
		} catch ( \Exception $e ) {
			$this->logger->error( sprintf( 'Error processing deferred webhook event %1$s. Args: %2$s. Reason: %3$s', $type, wp_json_encode( $args ), $e->getMessage() ), 'webhook' );
			throw $e;
		}
	}

	/**
	 * @param array $args
	 *
	 * @return \WC_Order|null
	 */
	private function get_order( $args ) {
		$order = isset( $args['order_id'] ) ? wc_get_order( absint( $args['order_id'] ) ) : null;

		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * Returns true if the order's payment still needs to be completed by a capture webhook.
	 *
	 * @param \WC_Order $order
	 *
	 * @return bool
	 */
	public function needs_payment_complete( \WC_Order $order ) {
		$txn_id = $order->get_transaction_id();

		// An authorized order can have a paid date if the authorized status is processing, so also check if it's uncaptured.
		return ! $order->get_date_paid() || ( $txn_id && $txn_id === $order->get_meta( Constants::AUTHORIZATION_ID ) );
	}

	/**
	 * @param \WC_Order $order
	 * @param string    $capture_id
	 * @param string    $paypal_order_id
	 *
	 * @throws \Exception
	 */
	private function process_capture_completed( \WC_Order $order, $capture_id, $paypal_order_id ) {
		if ( ! $capture_id || ! $this->needs_payment_complete( $order ) ) {
			return;
		}
		// Only orders paid with one of this plugin's gateways are processed. The merchant may have changed the order's
		// payment method, or the capture's custom_id names an order paid another way (e.g. BACS).
		$payment_method = wc_ppcp_get_container()->get( PaymentMethodRegistry::class )->get_payment_method( $order->get_payment_method() );
		if ( ! $payment_method ) {
			$this->logger->info( sprintf( 'Capture %1$s skipped via %2$s. Order %3$s payment method %4$s is not a PayPal plugin gateway.', $capture_id, __METHOD__, $order->get_id(), $order->get_payment_method() ), 'webhook' );

			return;
		}
		$this->payment_handler->set_payment_method( $payment_method );
		// The webhook's order ID is used first since the order meta may not have been saved, e.g. a network error during checkout.
		$paypal_order_id = $paypal_order_id ?: $order->get_meta( Constants::ORDER_ID );
		if ( ! $paypal_order_id ) {
			return;
		}
		$paypal_order = $this->client->orderMode( $order )->orders->retrieve( $paypal_order_id );
		if ( is_wp_error( $paypal_order ) ) {
			/**
			 * @var \WP_Error $paypal_order
			 */
			throw new \Exception( $paypal_order->get_error_message() );
		}
		$capture = $this->get_capture( $paypal_order, $capture_id );
		if ( ! $capture ) {
			throw new \Exception( sprintf( 'Capture %1$s not found in PayPal order %2$s.', $capture_id, $paypal_order_id ) );
		}
		// Remove the fee data so it's not duplicated
		$order->update_meta_data( Constants::PAYPAL_FEE, 0 );
		$order->update_meta_data( Constants::PAYPAL_NET, 0 );

		// Same check as the payment handler's validate_paypal_order(). The PayPal order may have been created or captured
		// outside the plugin (e.g. in the browser) with a custom_id that names this order, so don't trust its amount.
		if ( ! $this->payment_handler->is_valid_completed_order_amount( $paypal_order, $order ) ) {
			$this->logger->error( sprintf( 'PayPal order %1$s amount is less than order %2$s total. The order will be placed on hold via %3$s.', $paypal_order->getId(), $order->get_id(), __METHOD__ ), 'webhook' );
			$this->payment_handler->payment_requires_review( $order, new PaymentResult( $paypal_order, $order, $payment_method ) );

			return;
		}

		PayPalFee::add_fee_to_order( $order, $capture->seller_receivable_breakdown, false );

		$order->delete_meta_data( Constants::CAPTURE_STATUS );
		$order->payment_complete( $capture->getId() );
		$this->payment_handler->save_order_meta_data( $order, $paypal_order );
	}

	/**
	 * @param \PaymentPlugins\PayPalSDK\Order $paypal_order
	 * @param string                          $capture_id
	 *
	 * @return \PaymentPlugins\PayPalSDK\Capture|null
	 */
	private function get_capture( $paypal_order, $capture_id ) {
		foreach ( $paypal_order->purchase_units ?? [] as $purchase_unit ) {
			foreach ( $purchase_unit->payments->captures ?? [] as $capture ) {
				if ( $capture->id === $capture_id ) {
					return $capture;
				}
			}
		}

		return null;
	}

	/**
	 * @param \WC_Order $order
	 * @param string    $capture_id
	 */
	private function process_capture_denied( \WC_Order $order, $capture_id ) {
		if ( ! $capture_id || $order->has_status( 'cancelled' ) || $order->get_transaction_id() !== $capture_id ) {
			return;
		}
		$payment_method = wc_get_payment_gateway_by_order( $order );
		if ( $payment_method instanceof AbstractGateway ) {
			// set the payment handler status to 'void' so the OrderStatusController doesn't try to process a refund.
			$payment_method->payment_handler->set_processing( 'void' );
		}
		$order->update_status( 'cancelled', sprintf( __( 'PayPal transaction %s has been cancelled.', 'pymntpl-paypal-woocommerce' ), $capture_id ) );
	}

	/**
	 * @param \WC_Order $order
	 * @param string    $refund_id
	 *
	 * @throws \Exception
	 */
	private function process_refund( \WC_Order $order, $refund_id ) {
		if ( ! $refund_id ) {
			return;
		}
		$refund = $this->client->orderMode( $order )->refunds->retrieve( $refund_id );
		if ( is_wp_error( $refund ) ) {
			/**
			 * @var \WP_Error $refund
			 */
			throw new \Exception( $refund->get_error_message() );
		}
		// The refund was created in WooCommerce, so there's nothing to do.
		if ( QueryUtil::get_wc_refund_from_paypal_refund( $refund ) ) {
			return;
		}
		$wc_refund = wc_create_refund( [
			'amount'   => $refund->amount->value,
			'reason'   => isset( $refund->note_to_payer ) ? $refund->note_to_payer : __( 'Refund created within PayPal.', 'pymntpl-paypal-woocommerce' ),
			'order_id' => $order->get_id()
		] );
		if ( is_wp_error( $wc_refund ) ) {
			$this->logger->info( sprintf( 'Error processing refund for order %s. Reason: %s', $order->get_id(), $wc_refund->get_error_message() ) );
		} else {
			// update the net amount since the refund affects that
			PayPalFee::update_net_from_refund( $refund, $order );
			$wc_refund->update_meta_data( Constants::PAYPAL_REFUND, $refund->id );
			$wc_refund->save();
			$order->add_order_note( sprintf( __( 'Order refunded in PayPal. Amount: %1$s. Refund ID: %2$s', 'pymntpl-paypal-woocommerce' ),
				wc_price( $refund->amount->value, [ 'currency' => $refund->amount->currency_code ] ), $refund->id ) );
		}
	}

}