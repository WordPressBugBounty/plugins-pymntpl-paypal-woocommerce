<?php

namespace PaymentPlugins\WooCommerce\PPCP;

use PaymentPlugins\WooCommerce\PPCP\Admin\Settings\AdvancedSettings;
use PaymentPlugins\WooCommerce\PPCP\Utilities\QueryUtil;
use PaymentPlugins\WooCommerce\PPCP\Webhooks\DeferredWebhookHandler;


class WebhookEventReceiver {

	private $client;

	private $payment_handler;

	private $logger;

	private $deferred_handler;

	public function __construct( WPPayPalClient $client, PaymentHandler $payment_handler, Logger $logger, DeferredWebhookHandler $deferred_handler ) {
		$this->client           = $client;
		$this->payment_handler  = $payment_handler;
		$this->logger           = $logger;
		$this->deferred_handler = $deferred_handler;
		$this->initialize();
	}

	private function initialize() {
		add_action( 'wc_ppcp_webhook_event_payment.capture.completed', [ $this, 'do_capture_completed' ], 10, 2 );
		add_action( 'wc_ppcp_webhook_event_payment.capture.refunded', [ $this, 'do_refund_processed' ], 10, 2 );
		add_action( 'wc_ppcp_webhook_event_payment.capture.denied', [ $this, 'do_capture_denied' ], 10, 2 );
		add_action( 'wc_ppcp_webhook_event_customer.dispute.created', [ $this, 'do_dispute_created' ], 10, 2 );
		add_action( 'wc_ppcp_webhook_event_customer.dispute.resolved', [ $this, 'do_dispute_resolved' ], 10, 2 );
	}

	/**
	 * @param \PaymentPlugins\PayPalSDK\Capture      $capture
	 * @param \PaymentPlugins\PayPalSDK\WebhookEvent $event
	 */
	public function do_capture_completed( $capture, $event ) {
		if ( $capture && $capture->getCustomId() ) {
			$order = wc_get_order( $capture->getCustomId() );
			if ( $order instanceof \WC_Order && $this->deferred_handler->needs_payment_complete( $order ) ) {
				$this->deferred_handler->schedule( $event->event_type, [
					'order_id'        => $order->get_id(),
					'capture_id'      => $capture->getId(),
					'paypal_order_id' => $capture->supplementary_data->related_ids->order_id ?? ''
				] );
			}
		}
	}

	/**
	 * @param \PaymentPlugins\PayPalSDK\Capture      $capture
	 * @param \PaymentPlugins\PayPalSDK\WebhookEvent $event
	 *
	 * @return void
	 */
	public function do_capture_denied( $capture, $event ) {
		$orders = wc_get_orders( [
			'type'           => 'shop_order',
			'limit'          => 1,
			'return'         => 'objects',
			'transaction_id' => $capture->getId()
		] );
		if ( $orders ) {
			$order = $orders[0];
			if ( $order && ! $order->has_status( 'cancelled' ) ) {
				$this->deferred_handler->schedule( $event->event_type, [
					'order_id'   => $order->get_id(),
					'capture_id' => $capture->getId()
				] );
			}
		}
	}

	/**
	 * @param \PaymentPlugins\PayPalSDK\Refund       $refund
	 * @param \PaymentPlugins\PayPalSDK\WebhookEvent $event
	 */
	public function do_refund_processed( $refund, $event ) {
		if ( isset( $refund->custom_id ) ) {
			$order = wc_get_order( $refund->custom_id );
			if ( $order && ! QueryUtil::get_wc_refund_from_paypal_refund( $refund ) ) {
				$this->deferred_handler->schedule( $event->event_type, [
					'order_id'  => $order->get_id(),
					'refund_id' => $refund->id
				] );
			}
		}
	}

	public function do_dispute_created( $dispute, $event ) {
		/**
		 * @var AdvancedSettings $settings
		 */
		$settings = wc_ppcp_get_container()->get( AdvancedSettings::class );
		$enabled  = wc_string_to_bool( $settings->get_option( 'dispute_created', 'yes' ) );
		if ( $enabled ) {
			$status = $settings->get_option( 'dispute_created_status', 'on-hold' );
			foreach ( $dispute->disputed_transactions as $txn ) {
				$txn_id = $txn->seller_transaction_id;
				$order  = QueryUtil::get_wc_order_from_paypal_txn( $txn_id );
				if ( $order ) {
					$order->update_meta_data( Constants::DISPUTE_STATUS, $order->get_status() );
					$order->update_status( $status, sprintf( __( 'Dispute %1$s created. Dispute reason: %2$s.', 'pymntpl-paypal-woocommerce' ), $dispute->dispute_id, $dispute->reason ) );
				}
			}
		}
	}

	public function do_dispute_resolved( $dispute, $event ) {
		/**
		 * @var AdvancedSettings $settings
		 */
		$settings = wc_ppcp_get_container()->get( AdvancedSettings::class );
		$enabled  = wc_string_to_bool( $settings->get_option( 'dispute_resolved', 'yes' ) );
		if ( $enabled ) {
			$dispute_created_status = preg_replace( '/^wc-/', '', $settings->get_option( 'dispute_created_status', 'on-hold' ) );
			foreach ( $dispute->disputed_transactions as $txn ) {
				$txn_id = $txn->seller_transaction_id;
				$order  = QueryUtil::get_wc_order_from_paypal_txn( $txn_id );
				if ( $order ) {
					$status = $order->get_meta( Constants::DISPUTE_STATUS );
					$order->delete_meta_data( Constants::DISPUTE_STATUS );
					// Only restore the status if the order is still in the status set when the dispute was created, e.g. a refunded order stays refunded.
					if ( ! $status || ! $order->has_status( $dispute_created_status ) ) {
						if ( ! $status ) {
							$reason = __( 'No order status was saved when the dispute was created.', 'pymntpl-paypal-woocommerce' );
						} else {
							$reason = sprintf(
								__( 'The order status %1$s does not match the dispute created status %2$s.', 'pymntpl-paypal-woocommerce' ),
								wc_get_order_status_name( $order->get_status() ),
								wc_get_order_status_name( $dispute_created_status )
							);
						}
						$order->add_order_note( sprintf(
							__( 'Dispute %1$s resolved. The order status was not changed. %2$s', 'pymntpl-paypal-woocommerce' ),
							$dispute->dispute_id,
							$reason
						) );
						$order->save();
						continue;
					}
					$order->update_status( $status, sprintf( __( 'Dispute %1$s resolved.', 'pymntpl-paypal-woocommerce' ), $dispute->dispute_id ) );
				}
			}
		}
	}

}