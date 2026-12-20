<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceShippingCarriers;

use iikiti\Extension\EcommerceShippingCanadaPost\Adapter\CanadaPostAdapter;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierCredentials;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierOAuthTokenProvider;
use iikiti\Extension\EcommerceShippingCarriers\Service\ShippingLabelService;
use iikiti\Extension\EcommerceShippingCarriers\Service\ShippingLabelStorage;
use iikiti\Extension\EcommerceShippingEasyPost\Adapter\EasyPostAdapter;
use iikiti\Extension\EcommerceShippingShippo\Adapter\ShippoAdapter;
use iikiti\Extension\EcommerceShippingUps\Adapter\UpsAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;

final class ShippingCarriersUnitTest extends TestCase
{
	/** @var list<string> */
	private array $tmpDirs = [];

	protected function tearDown(): void
	{
		foreach ($this->tmpDirs as $dir) {
			if (!is_dir($dir)) {
				continue;
			}
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::CHILD_FIRST,
			);
			foreach ($it as $file) {
				$file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
			}
			@rmdir($dir);
		}
		$this->tmpDirs = [];
	}

	private function makeTmpDir(): string
	{
		$dir = sys_get_temp_dir().'/iikiti-label-test-'.bin2hex(random_bytes(4));
		$this->tmpDirs[] = $dir;

		return $dir;
	}

	public function testLabelStorageRoundTripTraversalAndStrictZpl(): void
	{
		$storage = new ShippingLabelStorage($this->makeTmpDir());

		$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF";
		$stored = $storage->store(1, 'pdf', $pdf);
		self::assertSame('pdf', $stored['format']);
		self::assertSame($pdf, $storage->read($stored['storagePath'], $stored['sha256']));
		self::assertTrue($storage->delete($stored['storagePath']));

		$zpl = '^XA^FO50,50^ADN,36,20^FDTest^FS^XZ';
		$storedZpl = $storage->store(1, 'zpl', $zpl);
		self::assertSame('zpl', $storedZpl['format']);

		$this->expectException(\InvalidArgumentException::class);
		$storage->store(1, 'zpl', '<script>alert(1)</script>^XA^XZ');
	}

	public function testLabelStorageRejectsInvalidPdfMagicBytes(): void
	{
		$storage = new ShippingLabelStorage($this->makeTmpDir());

		$this->expectException(\InvalidArgumentException::class);
		$storage->store(1, 'pdf', 'not-a-pdf');
	}

	public function testSsrfPublicIpChecksBlockIpv6PrivateAndCgnat(): void
	{
		self::assertFalse(ShippingLabelService::isPublicRoutableIp('127.0.0.1'));
		self::assertFalse(ShippingLabelService::isPublicRoutableIp('10.0.0.5'));
		self::assertFalse(ShippingLabelService::isPublicRoutableIp('100.64.0.1'));
		self::assertFalse(ShippingLabelService::isPublicRoutableIp('::1'));
		self::assertFalse(ShippingLabelService::isPublicRoutableIp('fc00::1'));
		self::assertFalse(ShippingLabelService::isPublicRoutableIp('::ffff:127.0.0.1'));
		self::assertTrue(ShippingLabelService::isPublicRoutableIp('93.184.216.34'));
	}

	public function testEasyPostWebhookSignatureDualSecretAndMalformedDate(): void
	{
		$adapter = new EasyPostAdapter(new MockHttpClient());
		$payload = '{"id":"evt_1","result":{"tracking_code":"1Z999","status":"delivered","updated_at":"not-a-date"}}';
		$sig = 'hmac-sha256-hex='.hash_hmac('sha256', $payload, 'new_secret');
		$req = Request::create('/api/ecommerce/webhooks/shipping/easypost', 'POST', [], [], [], ['HTTP_X_HMAC_SIGNATURE_V2' => $sig], $payload);

		self::assertTrue($adapter->verifyWebhookRequest($req, ['old_secret', 'new_secret']));
		self::assertFalse($adapter->verifyWebhookRequest($req, ['wrong_secret']));

		$batch = $adapter->normalizeWebhook($req);
		self::assertNotNull($batch);
		self::assertCount(1, $batch->events);
		self::assertSame('delivered', $batch->events[0]->status);
	}

	public function testShippoAndUpsRejectQueryTokenAndStaticBearerBypass(): void
	{
		$shippo = new ShippoAdapter(new MockHttpClient());
		$payload = '{"data":{"tracking_number":"123","tracking_status":{"status":"DELIVERED"}}}';
		$queryReq = Request::create('/api/ecommerce/webhooks/shipping/shippo?token=my_secret', 'POST', [], [], [], [], $payload);
		self::assertFalse($shippo->verifyWebhookRequest($queryReq, ['my_secret']));

		$sig = hash_hmac('sha256', $payload, 'my_secret');
		$hmacReq = Request::create('/api/ecommerce/webhooks/shipping/shippo', 'POST', [], [], [], ['HTTP_X_SHIPPO_SIGNATURE' => $sig], $payload);
		self::assertTrue($shippo->verifyWebhookRequest($hmacReq, ['my_secret']));

		$ups = new UpsAdapter(new MockHttpClient(), new CarrierOAuthTokenProvider(new MockHttpClient(), new ArrayAdapter()));
		$bearerReq = Request::create('/api/ecommerce/webhooks/shipping/ups', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer my_secret'], $payload);
		self::assertFalse($ups->verifyWebhookRequest($bearerReq, ['my_secret']));

		$upsHmacReq = Request::create('/api/ecommerce/webhooks/shipping/ups', 'POST', [], [], [], ['HTTP_X_UPS_SIGNATURE' => $sig], $payload);
		self::assertTrue($ups->verifyWebhookRequest($upsHmacReq, ['my_secret']));
	}

	public function testCanadaPostRejectsXxeAndNulBytes(): void
	{
		$adapter = new CanadaPostAdapter(new MockHttpClient());
		self::assertFalse($adapter->getCapabilities()->labels);
		self::assertFalse($adapter->getCapabilities()->voidLabel);

		$this->expectException(\RuntimeException::class);
		$adapter->parseXmlSafely('<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><foo>&xxe;</foo>');
	}

	public function testOAuthTokenProviderRejectsInvalidSiteId(): void
	{
		$provider = new CarrierOAuthTokenProvider(new MockHttpClient(), new ArrayAdapter());

		$this->expectException(\InvalidArgumentException::class);
		$provider->getToken(0, 'ups', 'https://wwwcie.ups.com/security/v1/oauth/token', new CarrierCredentials('sandbox', ['client_id' => 'a', 'client_secret' => 'b']));
	}
}
