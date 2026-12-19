<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceSquare;

use iikiti\Extension\EcommercePayments\Controller\Api\PaymentWebhookController;
use PHPUnit\Framework\TestCase;

final class SquareTerminalWebhookSummaryTest extends TestCase
{
	public function testWebhookSummaryExtractsSquareTerminalCheckoutIdAndStatus(): void
	{
		$payload = [
			'type' => 'terminal.checkout.updated',
			'data' => [
				'object' => [
					'checkout' => [
						'id' => 'chk_sq_999',
						'status' => 'COMPLETED',
					],
				],
			],
		];

		$summary = PaymentWebhookController::extractSafeSummary($payload, 'square', 'terminal.checkout.updated');
		self::assertSame('chk_sq_999', $summary['gatewayReference']);
		self::assertSame('COMPLETED', $summary['status']);
	}

	public function testWebhookSummaryExtractsStripePaymentIntentAndStatus(): void
	{
		$payload = [
			'type' => 'payment_intent.succeeded',
			'data' => [
				'object' => [
					'id' => 'pi_term_456',
					'status' => 'succeeded',
				],
			],
		];

		$summary = PaymentWebhookController::extractSafeSummary($payload, 'stripe', 'payment_intent.succeeded');
		self::assertSame('pi_term_456', $summary['gatewayReference']);
		self::assertSame('succeeded', $summary['status']);
	}
}
