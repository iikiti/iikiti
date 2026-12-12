<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Maintenance;

use iikiti\CMS\Maintenance\Mode\MaintenanceMode;
use iikiti\CMS\Maintenance\Mode\MaintenancePolicy;
use PHPUnit\Framework\TestCase;

final class MaintenancePolicyTest extends TestCase
{
	public function testFromInputNormalizesCidrsAndSanitizesLogoUrl(): void
	{
		$policy = MaintenancePolicy::fromInput([
			'mode' => 'maintenance',
			'title' => '  Planned Upgrade  ',
			'message' => '  Back soon  ',
			'retryAfterSeconds' => 600,
			'estimatedEndAt' => '2026-12-12T18:00:00+00:00',
			'logoUrl' => 'https://cdn.example.com/logo.png',
			'allowlistedCidrs' => ['192.0.2.5', '192.0.2.5/32', '2001:db8::1/64'],
			'bypassAdmins' => false,
		], isProduction: true);

		self::assertSame(MaintenanceMode::Maintenance, $policy->mode);
		self::assertSame('Planned Upgrade', $policy->title);
		self::assertSame('Back soon', $policy->message);
		self::assertSame(600, $policy->retryAfterSeconds);
		self::assertSame('https://cdn.example.com/logo.png', $policy->logoUrl);
		self::assertSame(['192.0.2.5/32', '2001:db8::/64'], $policy->allowlistedCidrs);
		self::assertFalse($policy->bypassAdmins);
	}

	public function testRejectsUnsafeLogoUrlInProduction(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		MaintenancePolicy::fromInput([
			'mode' => 'maintenance',
			'logoUrl' => 'javascript:alert(1)',
		], isProduction: true);
	}

	public function testRejectsHttpLogoUrlInProduction(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		MaintenancePolicy::fromInput([
			'mode' => 'maintenance',
			'logoUrl' => 'http://example.com/logo.png',
		], isProduction: true);
	}

	public function testComputeRetryAfterUsesFutureEstimatedEndAt(): void
	{
		$now = new \DateTimeImmutable('2026-12-12T12:00:00Z');
		$policy = new MaintenancePolicy(
			mode: MaintenanceMode::Maintenance,
			retryAfterSeconds: 300,
			estimatedEndAt: new \DateTimeImmutable('2026-12-12T12:20:00Z'),
		);

		self::assertSame(1200, $policy->computeRetryAfterSeconds($now));
	}

	public function testRejectsNonStringLogoUrlWithInvalidArgumentException(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		MaintenancePolicy::fromInput([
			'mode' => 'maintenance',
			'logoUrl' => ['not-a-string'],
		], isProduction: true);
	}

	public function testAllowsRootRelativeLogoUrlAndHttpInDev(): void
	{
		$prod = MaintenancePolicy::fromInput(['mode' => 'maintenance', 'logoUrl' => '/build/images/logo.png'], isProduction: true);
		self::assertSame('/build/images/logo.png', $prod->logoUrl);

		$dev = MaintenancePolicy::fromInput(['mode' => 'maintenance', 'logoUrl' => 'http://localhost/logo.png'], isProduction: false);
		self::assertSame('http://localhost/logo.png', $dev->logoUrl);
	}
}
