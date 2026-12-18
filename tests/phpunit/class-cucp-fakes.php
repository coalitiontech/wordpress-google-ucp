<?php
/**
 * Test doubles for payment gateways and logging.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Logger;
use Coalition\GoogleUCP\PaymentAdapterInterface;

/** Real-gateway stand-in (id "stripe"): available, always succeeds. */
class Cucp_Fake_Real_Adapter implements PaymentAdapterInterface {
	public int $charges = 0;
	public function get_id(): string {
		return 'stripe';
	}
	public function is_available(): bool {
		return true;
	}
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		++$this->charges;
		return [
			'success'        => true,
			'transaction_id' => 'ch_real_1',
			'error_code'     => '',
			'error_message'  => '',
			'is_decline'     => false,
		];
	}
}

/** Available gateway whose bank declines the card. */
class Cucp_Fake_Declining_Adapter extends Cucp_Fake_Real_Adapter {
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		return [
			'success'        => false,
			'transaction_id' => '',
			'error_code'     => 'card_declined',
			'error_message'  => 'raw gateway decline text',
			'is_decline'     => true,
		];
	}
}

/** Available gateway that fails technically (no bank decision). */
class Cucp_Fake_Broken_Adapter extends Cucp_Fake_Real_Adapter {
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		return [
			'success'        => false,
			'transaction_id' => '',
			'error_code'     => 'timeout',
			'error_message'  => 'gateway timeout',
			'is_decline'     => false,
		];
	}
}

/** Logger that records entries instead of writing them. */
class Cucp_Recording_Logger extends Logger {
	public array $entries = [];
	public function log( string $level, string $message, array $context = [] ): void {
		$this->entries[] = [ $level, $message, $context ];
	}
	public function has_level( string $level ): bool {
		foreach ( $this->entries as $entry ) {
			if ( $level === $entry[0] ) {
				return true;
			}
		}
		return false;
	}
}
