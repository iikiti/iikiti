<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Maintenance;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HealthProbeControllerTest extends WebTestCase
{
	public function testHealthzAndReadyzReturn200MinimalJson(): void
	{
		$client = static::createClient();

		$client->request('GET', '/healthz');
		self::assertResponseIsSuccessful();
		self::assertSame(['status' => 'ok'], json_decode((string) $client->getResponse()->getContent(), true, 16, JSON_THROW_ON_ERROR));
		self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));

		$client->request('GET', '/readyz');
		self::assertResponseIsSuccessful();
		self::assertSame(['status' => 'ok'], json_decode((string) $client->getResponse()->getContent(), true, 16, JSON_THROW_ON_ERROR));
		self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));

		// Unauthorized verbose request must still return minimal payload only.
		$client->request('GET', '/readyz?verbose=1');
		self::assertResponseIsSuccessful();
		self::assertSame('{"status":"ok"}', (string) $client->getResponse()->getContent());
	}
}
