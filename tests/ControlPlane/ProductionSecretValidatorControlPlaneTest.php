<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ControlPlane;

use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Security\ProductionSecretValidator;
use PHPUnit\Framework\TestCase;

final class ProductionSecretValidatorControlPlaneTest extends TestCase
{
	public function testControlPlaneRequiresValidEd25519KeyringAndAllowedHostsInProd(): void
	{
		$validator = new ProductionSecretValidator(
			'prod',
			str_repeat('b', 40),
			str_repeat('a', 40),
			str_repeat('c', 40),
			str_repeat('d', 40),
			str_repeat('e', 40),
			null,
			new RuntimeModeContext('control_plane', '', []),
			['k1' => 'not-a-valid-ed25519-key'],
			'k1',
		);

		$this->expectException(\RuntimeException::class);
		$validator->validate();
	}

	public function testSiteRuntimeRequiresValidUuidAndSecretsKeyringInProd(): void
	{
		$validator = new ProductionSecretValidator(
			'prod',
			str_repeat('b', 40),
			str_repeat('a', 40),
			str_repeat('c', 40),
			str_repeat('d', 40),
			str_repeat('e', 40),
			null,
			new RuntimeModeContext('site_runtime', '01950000-0000-7000-8000-000000000001'),
			[],
			'',
			[],
			'',
		);

		$this->expectException(\RuntimeException::class);
		$validator->validate();
	}

	public function testControlPlanePassesWithValidProdConfig(): void
	{
		$kp = ControlPlaneSigningKeyring::generateKeypair('k1');
		$validator = new ProductionSecretValidator(
			'prod',
			str_repeat('b', 40),
			str_repeat('a', 40),
			str_repeat('c', 40),
			str_repeat('d', 40),
			str_repeat('e', 40),
			null,
			new RuntimeModeContext('control_plane', '', ['site-a.example.com']),
			['k1' => $kp['secretKeyBase64']],
			'k1',
		);

		$validator->validate();
		$this->addToAssertionCount(1);
	}
}
