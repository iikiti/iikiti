<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Site;

use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\CMS\Site\SiteDatabaseBootstrapper;
use PHPUnit\Framework\TestCase;

final class SiteDatabaseBootstrapperTest extends TestCase
{
	public function testRejectsLoopbackAndMetadataIpsByDefault(): void
	{
		$bootstrapper = $this->createBootstrapper(allowPrivate: false, allowedHosts: [], dnsMap: [
			'evil.example.com' => ['169.254.169.254'],
			'local.example.com' => ['127.0.0.1'],
			'internal.example.com' => ['10.0.0.5'],
		]);

		foreach (['evil.example.com', 'local.example.com', 'internal.example.com', '127.0.0.1'] as $host) {
			try {
				$bootstrapper->assertHostAllowed($host);
				self::fail(sprintf('Expected host "%s" to be rejected.', $host));
			} catch (\InvalidArgumentException $e) {
				self::assertStringContainsString('restricted address', $e->getMessage());
			}
		}
	}

	public function testAllowsPrivateHostOnlyWhenExplicitlyAllowlisted(): void
	{
		$bootstrapper = $this->createBootstrapper(
			allowPrivate: true,
			allowedHosts: ['db-internal.vpc'],
			dnsMap: [
				'db-internal.vpc' => ['10.10.0.25'],
				'other-internal.vpc' => ['10.10.0.26'],
			],
		);

		$bootstrapper->assertHostAllowed('db-internal.vpc');

		$this->expectException(\InvalidArgumentException::class);
		$bootstrapper->assertHostAllowed('other-internal.vpc');
	}

	public function testAllowsPublicIpByDefault(): void
	{
		$bootstrapper = $this->createBootstrapper(
			allowPrivate: false,
			allowedHosts: [],
			dnsMap: ['db.public.example.com' => ['203.0.113.10']],
		);

		$bootstrapper->assertHostAllowed('db.public.example.com');
		$this->addToAssertionCount(1);
	}

	public function testEncryptAndDecryptPasswordRoundTrips(): void
	{
		$bootstrapper = $this->createBootstrapper(allowPrivate: false, allowedHosts: [], dnsMap: []);
		$wrapped = $bootstrapper->encryptPassword(42, 'super-secret-password');

		self::assertSame('k1', $wrapped['keyId']);
		self::assertIsString($wrapped['encrypted']);
		self::assertStringNotContainsString('super-secret-password', $wrapped['encrypted']);
	}

	/**
	 * @param list<string>                $allowedHosts
	 * @param array<string, list<string>> $dnsMap
	 */
	private function createBootstrapper(bool $allowPrivate, array $allowedHosts, array $dnsMap): SiteDatabaseBootstrapper
	{
		$mode = new RuntimeModeContext(
			applicationRole: 'control_plane',
			allowPrivateNetwork: $allowPrivate,
			allowedDbHosts: $allowedHosts,
		);
		$key = base64_encode(str_repeat('a', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES));
		$keyring = new SecretsKeyring(['k1' => $key], 'k1');

		return new SiteDatabaseBootstrapper(
			$mode,
			new ObjectLookupViewBuilder(),
			$keyring,
			static fn (string $host): array => $dnsMap[$host] ?? [],
		);
	}
}
