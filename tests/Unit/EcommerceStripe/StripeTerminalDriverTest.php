<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceStripe;

use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceStripe\Config\StripeCredentialResolver;
use iikiti\Extension\EcommerceStripe\Terminal\StripeTerminalDriver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class StripeTerminalDriverTest extends TestCase
{
	public function testListReadersInitiateWaitingErrorAndCancel(): void
	{
		$responses = [
			new MockResponse((string) json_encode([
				'data' => [
					['id' => 'tmr_123', 'label' => 'Front Desk', 'status' => 'online', 'device_type' => 'bbpos_wisepos_e'],
				],
			])),
			new MockResponse((string) json_encode(['id' => 'pi_pos_123', 'status' => 'requires_payment_method'])),
			new MockResponse((string) json_encode(['id' => 'tmr_123', 'action' => ['status' => 'in_progress']])),
			// Waiting for card tap: requires_payment_method WITHOUT last_payment_error => in_progress
			new MockResponse((string) json_encode(['id' => 'pi_pos_123', 'status' => 'requires_payment_method'])),
			// Actual card decline: requires_payment_method WITH last_payment_error => failed (scrubbed message)
			new MockResponse((string) json_encode(['id' => 'pi_pos_123', 'status' => 'requires_payment_method', 'last_payment_error' => ['message' => 'sensitive raw msg']])),
			new MockResponse((string) json_encode(['id' => 'pi_pos_123', 'status' => 'succeeded'])),
			new MockResponse((string) json_encode(['id' => 'tmr_123'])),
			new MockResponse((string) json_encode(['id' => 'pi_pos_123', 'status' => 'canceled'])),
		];
		$client = new MockHttpClient($responses);
		$creds = new StripeCredentialResolver(envSecretKey: 'sk_test_123');
		$driver = new StripeTerminalDriver($client, $creds);

		$readers = $driver->listReaders(1);
		self::assertCount(1, $readers);
		self::assertSame('tmr_123', $readers[0]['externalId']);

		$init = $driver->initiatePayment(1, 'tmr_123', Money::ofMinor(1999, 'USD'), 'idem_pos_1', ['order_number' => 'ORD-500']);
		self::assertSame('in_progress', $init->state);
		self::assertSame('pi_pos_123', $init->externalCheckoutId);

		$waiting = $driver->getPaymentStatus(1, 'pi_pos_123');
		self::assertSame('in_progress', $waiting->state);

		$failed = $driver->getPaymentStatus(1, 'pi_pos_123');
		self::assertSame('failed', $failed->state);
		self::assertSame('Card-present payment failed on the terminal.', $failed->failureReason);

		$status = $driver->getPaymentStatus(1, 'pi_pos_123');
		self::assertSame('succeeded', $status->state);

		$driver->cancelPayment(1, 'tmr_123', 'pi_pos_123');
	}
}
