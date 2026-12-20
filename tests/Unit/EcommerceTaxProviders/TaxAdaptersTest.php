<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceTaxProviders;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceTaxAvalara\Adapter\AvalaraAvaTaxAdapter;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxCommitRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxLineItem;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxVoidRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\TaxProviderCredentials;
use iikiti\Extension\EcommerceTaxProviders\Service\TaxProviderCredentialResolver;
use iikiti\Extension\EcommerceTaxProviders\Service\VatValidationService;
use iikiti\Extension\EcommerceTaxStripe\Adapter\StripeTaxAdapter;
use iikiti\Extension\EcommerceTaxTaxJar\Adapter\TaxJarAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TaxAdaptersTest extends TestCase
{
	public function testStripeTaxCalculateCommitAndIdempotentReversal(): void
	{
		$capturedHeaders = [];
		$client = new MockHttpClient([
			new MockResponse((string) json_encode([
				'id' => 'taxcalc_123',
				'tax_amount_exclusive' => 825,
				'tax_breakdown' => [
					['amount' => 825, 'tax_rate_details' => ['tax_type' => 'sales_tax', 'percentage_decimal' => '8.25']],
				],
			])),
			new MockResponse((string) json_encode(['id' => 'tax_tx_456'])),
			static function (string $method, string $url, array $options) use (&$capturedHeaders): MockResponse {
				$capturedHeaders = $options['normalized_headers'] ?? [];

				return new MockResponse((string) json_encode(['id' => 'tax_rev_789']));
			},
		]);

		$adapter = new StripeTaxAdapter($client);
		$creds = new TaxProviderCredentials('sandbox', ['secret_key' => 'sk_test_123']);

		$quote = $adapter->calculate(
			new LiveTaxRequest(1, 'USD', [new LiveTaxLineItem('SKU-1', 1, 10000, 'txcd_99999999')], 0, 0, false, ['country' => 'US', 'state' => 'CA', 'postalCode' => '94105']),
			$creds,
		);
		self::assertSame(825, $quote->totalTax->amountMinor);
		self::assertSame('taxcalc_123', $quote->calculationRef);

		$commit = $adapter->commit(new LiveTaxCommitRequest(1, 10, 'ORD-10', 'USD', 825, 'taxcalc_123'), $creds);
		self::assertTrue($commit->success);
		self::assertSame('tax_tx_456', $commit->externalTransactionId);

		self::assertTrue($adapter->voidOrRefund(new LiveTaxVoidRequest(1, 10, 'ORD-10', 'tax_tx_456', 'USD', 200, 'partial_refund'), $creds));
		self::assertArrayHasKey('idempotency-key', $capturedHeaders);
	}

	public function testAvalaraCalculateCommitReturnInvoiceAndZeroDecimalJpy(): void
	{
		$sentPayloads = [];
		$client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sentPayloads): MockResponse {
			$sentPayloads[] = json_decode($options['body'] ?? '{}', true);

			return new MockResponse((string) json_encode([
				'code' => 'AVA-001',
				'totalTax' => 100,
				'summary' => [['taxName' => 'JP CONSUMPTION TAX', 'rate' => 0.10, 'tax' => 100]],
			]));
		});

		$adapter = new AvalaraAvaTaxAdapter($client);
		$creds = new TaxProviderCredentials('sandbox', ['account_id' => '123', 'license_key' => 'abc']);

		$quote = $adapter->calculate(
			new LiveTaxRequest(1, 'JPY', [new LiveTaxLineItem('SKU-JP', 1, 1000)], 0, 100, false, ['country' => 'JP'], ['country' => 'JP']),
			$creds,
		);
		self::assertSame(100, $quote->totalTax->amountMinor);
		self::assertSame(1000.0, (float) $sentPayloads[0]['lines'][0]['amount']);
		self::assertSame(100.0, (float) $sentPayloads[0]['discount']);

		$commit = $adapter->commit(
			new LiveTaxCommitRequest(1, 10, 'ORD-JP', 'JPY', 100, 'AVA-001', [], [new LiveTaxLineItem('SKU-JP', 1, 1000)], 1000, 0, 0, ['country' => 'JP']),
			$creds,
		);
		self::assertTrue($commit->success);
		self::assertSame('SalesInvoice', $sentPayloads[1]['type']);
		self::assertSame(1000.0, (float) $sentPayloads[1]['lines'][0]['amount']);

		self::assertTrue($adapter->voidOrRefund(new LiveTaxVoidRequest(1, 10, 'ORD-JP', 'AVA-001', 'JPY', 500, 'partial_refund'), $creds));
		self::assertSame('ReturnInvoice', $sentPayloads[2]['type']);
	}

	public function testTaxJarCalculateZeroDecimalAndCommitPayload(): void
	{
		$sentPayloads = [];
		$client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sentPayloads): MockResponse {
			$sentPayloads[] = json_decode($options['body'] ?? '{}', true);
			if (str_contains($url, '/taxes')) {
				return new MockResponse((string) json_encode(['tax' => ['amount_to_collect' => 7.25, 'rate' => 0.0725]]));
			}

			return new MockResponse((string) json_encode(['order' => ['transaction_id' => 'ORD-10']]));
		});

		$adapter = new TaxJarAdapter($client);
		$creds = new TaxProviderCredentials('sandbox', ['api_token' => 'tj_test_123']);

		$quote = $adapter->calculate(
			new LiveTaxRequest(1, 'USD', [new LiveTaxLineItem('SKU-1', 1, 10000, '20010')], 500, 100, false, ['country' => 'US', 'state' => 'FL', 'postalCode' => '33101']),
			$creds,
		);
		self::assertSame(725, $quote->totalTax->amountMinor);
		self::assertSame('20010', $sentPayloads[0]['line_items'][0]['product_tax_code']);

		$commit = $adapter->commit(
			new LiveTaxCommitRequest(1, 10, 'ORD-10', 'USD', 725, null, [], [new LiveTaxLineItem('SKU-1', 1, 10000)], 10000, 500, 100, ['country' => 'US', 'state' => 'FL', 'postalCode' => '33101']),
			$creds,
		);
		self::assertTrue($commit->success);
		self::assertSame(99.0, (float) $sentPayloads[1]['amount']);
		self::assertSame('FL', $sentPayloads[1]['to_state']);
	}

	public function testMoneyZeroDecimalHelpers(): void
	{
		$jpy = Money::fromMajorFloat(1250, 'JPY');
		self::assertSame(1250, $jpy->amountMinor);
		self::assertSame(1250.0, $jpy->toMajorFloat());

		$usd = Money::fromMajorFloat(12.34, 'USD');
		self::assertSame(1234, $usd->amountMinor);
		self::assertSame(12.34, $usd->toMajorFloat());
	}

	public function testVatReverseChargeRejectsDomesticBuyerWithForeignVatPrefix(): void
	{
		$em = $this->createStub(EntityManagerInterface::class);
		$service = new VatValidationService(new MockHttpClient(), $em, new TaxProviderCredentialResolver());

		// DE buyer (same as DE seller) supplying FR VAT ID MUST NOT get 0% reverse charge.
		self::assertFalse($service->isReverseChargeEligible(true, 'FR', 'DE', 'DE', true));
		// DE buyer supplying FR VAT ID when seller is FR MUST NOT get 0% reverse charge.
		self::assertFalse($service->isReverseChargeEligible(true, 'FR', 'DE', 'FR', true));
		// Genuine cross-border DE buyer with DE VAT ID and FR seller gets reverse charge.
		self::assertTrue($service->isReverseChargeEligible(true, 'DE', 'DE', 'FR', true));
	}
}
