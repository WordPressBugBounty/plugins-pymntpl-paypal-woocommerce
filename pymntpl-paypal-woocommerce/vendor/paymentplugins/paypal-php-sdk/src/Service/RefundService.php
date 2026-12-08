<?php


namespace PaymentPlugins\PayPalSDK\Service;


use PaymentPlugins\PayPalSDK\Refund;

class RefundService extends BaseService {

	protected $path = 'v2/payments';

	/**
	 * @param $id
	 * @param $options
	 *
	 * @return Refund
	 */
	public function retrieve( $id, $options = null ) {
		return $this->get( $this->buildPath( '/refunds/%s', $id ), Refund::class, null, $options );
	}

}