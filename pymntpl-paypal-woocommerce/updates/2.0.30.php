<?php
if ( function_exists( 'WC' ) ) {
	try {
		/**
		 * @var \PaymentPlugins\WooCommerce\PPCP\Payments\Gateways\ApplePayGateway $applepay_gateway
		 */
		$applepay_gateway = wc_ppcp_get_container()->get( \PaymentPlugins\WooCommerce\PPCP\Payments\Gateways\ApplePayGateway::class );

		// Disable Apple Pay all_browsers option for existing installs. New installs default to 'yes'.
		$applepay_gateway->update_option( 'all_browsers', 'no' );

		/**
		 * @var \PaymentPlugins\WooCommerce\PPCP\Logger $logger
		 */
		$logger = wc_ppcp_get_container()->get( \PaymentPlugins\WooCommerce\PPCP\Logger::class );
		$logger->info( 'Update 2.0.30 complete' );
	} catch ( \Exception $e ) {
		wc_get_logger()->error( sprintf( 'Error running update 2.0.30. Reason: %s', $e->getMessage() ), [ 'source' => 'wc-ppcp' ] );
	}
}