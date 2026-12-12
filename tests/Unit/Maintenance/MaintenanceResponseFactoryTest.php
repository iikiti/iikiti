<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Maintenance;

use iikiti\CMS\Maintenance\Mode\MaintenanceDecision;
use iikiti\CMS\Maintenance\Mode\MaintenanceMode;
use iikiti\CMS\Maintenance\Mode\MaintenancePolicy;
use iikiti\CMS\Maintenance\Mode\MaintenanceResponseFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class MaintenanceResponseFactoryTest extends TestCase
{
	public function testCreatesJson503ForApiRequestsWithHeaders(): void
	{
		$twig = new Environment(new FilesystemLoader(__DIR__.'/../../../templates'));
		$factory = new MaintenanceResponseFactory($twig, 'prod');

		$policy = new MaintenancePolicy(
			mode: MaintenanceMode::ReadOnly,
			title: 'DB Upgrade',
			message: 'Writes paused.',
			retryAfterSeconds: 180,
		);
		$decision = MaintenanceDecision::block('global', $policy, null, 'Acme');
		$response = $factory->create(Request::create('/api/pages', 'POST'), $decision);

		self::assertSame(503, $response->getStatusCode());
		self::assertSame('180', $response->headers->get('Retry-After'));
		self::assertSame('read_only', $response->headers->get('X-Iikiti-Maintenance'));
		self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

		$body = json_decode((string) $response->getContent(), true, 16, JSON_THROW_ON_ERROR);
		self::assertIsArray($body);
		self::assertSame('read_only', $body['mode']);
		self::assertSame('DB Upgrade', $body['title']);
	}

	public function testHtml503OmitsPastEstimatedEndAt(): void
	{
		$twig = new Environment(new FilesystemLoader(__DIR__.'/../../../templates'));
		$factory = new MaintenanceResponseFactory($twig, 'prod');

		$now = new \DateTimeImmutable('2026-12-12T12:00:00Z');
		$policy = new MaintenancePolicy(
			mode: MaintenanceMode::Maintenance,
			title: 'Upgrade',
			message: 'Back shortly.',
			retryAfterSeconds: 300,
			estimatedEndAt: new \DateTimeImmutable('2026-12-12T10:00:00Z'),
		);
		$decision = MaintenanceDecision::block('site', $policy, null, 'Acme Site');
		$response = $factory->create(Request::create('/about', 'GET'), $decision, $now);

		self::assertSame(503, $response->getStatusCode());
		self::assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
		self::assertStringContainsString('Acme Site', (string) $response->getContent());
		self::assertStringNotContainsString('Estimated return:', (string) $response->getContent());
	}
}
