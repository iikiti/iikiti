<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Ecommerce;

use iikiti\Extension\EcommerceCore\Contract\TaxSourceConfigDto;
use iikiti\Extension\EcommerceTax\Source\RemoteJsonTaxRateSource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EcommerceIntegrationTest extends TestCase
{
	public function testRemoteJsonTaxRateSourceRejectsInsecureUrlInProd(): void
	{
		$source = new RemoteJsonTaxRateSource(new MockHttpClient(), 'prod');
		$config = new TaxSourceConfigDto(siteId: 1, sourceCode: 'remote_json', endpointUrl: 'http://127.0.0.1/rates.json');

		$this->expectException(\InvalidArgumentException::class);
		$source->checkForUpdates($config);
	}

	public function testRemoteJsonTaxRateSourceHandles304AndDownload(): void
	{
		$json = json_encode([
			'version' => '2026-Q4',
			'rates' => [
				[
					'tax_class_code' => 'standard',
					'level' => 'national',
					'country_code' => 'CA',
					'rate_ppm' => 50000,
					'is_compound' => false,
					'priority' => 1,
					'label' => 'GST 5%',
				],
			],
		], JSON_THROW_ON_ERROR);

		$client = new MockHttpClient([
			new MockResponse('', ['http_code' => 304]),
			new MockResponse($json, ['http_code' => 200, 'response_headers' => ['ETag: "v2026q4"']]),
		]);

		$source = new RemoteJsonTaxRateSource($client, 'dev');
		$config = new TaxSourceConfigDto(siteId: 1, sourceCode: 'remote_json', endpointUrl: 'https://tax.example.test/rates.json', etag: '"v2026q4"');

		$check = $source->checkForUpdates($config);
		self::assertFalse($check->hasUpdate);

		$dataset = $source->downloadRates($config);
		self::assertSame('2026-Q4', $dataset->version);
		self::assertCount(1, $dataset->records);
		self::assertSame(50000, $dataset->records[0]->ratePpm);
	}
}
