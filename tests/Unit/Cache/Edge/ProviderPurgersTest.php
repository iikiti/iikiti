<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache\Edge;

use iikiti\CMS\Cache\Edge\PurgeContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use iikiti\CMS\Webhook\StandardWebhookSigner;
use iikiti\Extension\CdnCloudflare\Purger\CloudflareCdnPurger;
use iikiti\Extension\CdnFastly\Purger\FastlyCdnPurger;
use iikiti\Extension\CdnVarnish\Purger\VarnishCdnPurger;
use iikiti\Extension\CdnWebhook\Purger\WebhookCdnPurger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ProviderPurgersTest extends TestCase
{
	public function testPublicUrlValidatorRejectsSsrfTargets(): void
	{
		$validator = new PublicHttpUrlValidator();
		self::assertSame('https://cdn.example.com/purge', $validator->assertValid('https://cdn.example.com/purge'));

		foreach (['http://cdn.example.com/purge', 'https://127.0.0.1/purge', 'https://169.254.169.254/latest', 'https://100.64.0.1/purge', 'https://[::ffff:127.0.0.1]/purge', 'https://localhost/purge'] as $bad) {
			try {
				(void) $validator->assertValid($bad);
				self::fail('Expected InvalidArgumentException for '.$bad);
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testWebhookPurgerSignsAndDisablesRedirects(): void
	{
		$client = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
			self::assertSame('POST', $method);
			self::assertSame('https://cdn.example.com/purge', $url);
			self::assertSame(0, $options['max_redirects']);
			$headers = implode("\n", $options['headers']);
			self::assertStringContainsString('webhook-signature: v1,', $headers);

			return new MockResponse('{"ok":true}', ['http_code' => 200]);
		});

		$purger = new WebhookCdnPurger($client, new StandardWebhookSigner(), new PublicHttpUrlValidator(), allowPrivateNetwork: true);
		$ctx = new PurgeContext($this->siteWithId('5'), ['url' => 'https://cdn.example.com/purge'], static fn (): string => 'whsec_dGVzdA==');
		$res = $purger->purgeTags($ctx, ['obj_1', 'site_5']);

		self::assertTrue($res->success);
		self::assertSame(2, $res->purgedCount);
	}

	public function testCloudflarePurgerSendsTagsAndMarks429Retryable(): void
	{
		$zoneId = str_repeat('a', 32);
		$client = new MockHttpClient([
			new MockResponse('{"success":true}', ['http_code' => 200]),
			new MockResponse('{"success":false}', ['http_code' => 429]),
		]);

		$purger = new CloudflareCdnPurger($client);
		$ctx = new PurgeContext($this->siteWithId('5'), ['zoneId' => $zoneId], static fn (): string => 'cf-token');

		self::assertTrue($purger->purgeTags($ctx, ['obj_1'])->success);
		$rateLimited = $purger->purgeAll($ctx);
		self::assertFalse($rateLimited->success);
		self::assertTrue($rateLimited->retryable);
	}

	public function testFastlyPurgerSendsSurrogateKeyAndSoftPurge(): void
	{
		$client = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
			self::assertSame('POST', $method);
			self::assertSame('https://api.fastly.com/service/svc1234567890/purge', $url);
			$headers = implode("\n", $options['headers']);
			self::assertStringContainsString('Surrogate-Key: obj_1 obj_2', $headers);
			self::assertStringContainsString('Fastly-Soft-Purge: 1', $headers);

			return new MockResponse('{"status":"ok"}', ['http_code' => 200]);
		});

		$purger = new FastlyCdnPurger($client);
		$ctx = new PurgeContext($this->siteWithId('5'), ['serviceId' => 'svc1234567890', 'softPurge' => true], static fn (): string => 'fastly-key');
		self::assertTrue($purger->purgeTags($ctx, ['obj_1', 'obj_2'])->success);
	}

	public function testVarnishPurgerFansOutToEnvEndpoints(): void
	{
		$seen = [];
		$client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
			$seen[] = [$method, $url, implode("\n", $options['headers'])];

			return new MockResponse('', ['http_code' => 200]);
		});

		$purger = new VarnishCdnPurger($client, 'http://varnish-1:6081, http://varnish-2:6081');
		$ctx = new PurgeContext($this->siteWithId('5'), ['softPurge' => true], static fn (): string => 'v-secret');
		$res = $purger->purgeTags($ctx, ['obj_1', 'site_5']);

		self::assertTrue($res->success);
		self::assertCount(2, $seen);
		self::assertSame('PURGE', $seen[0][0]);
		self::assertStringContainsString('xkey-softpurge: obj_1 site_5', $seen[0][2]);
		self::assertStringContainsString('X-Varnish-Purge-Secret: v-secret', $seen[0][2]);
	}

	private function siteWithId(string $id): Site
	{
		$site = new Site();
		$ref = new \ReflectionProperty(DbObject::class, 'id');
		$ref->setValue($site, $id);

		return $site;
	}
}
