<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceLicensing;

use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\Extension\EcommerceLicensing\Service\LicenseKeyService;
use PHPUnit\Framework\TestCase;

final class LicenseKeyServiceTest extends TestCase
{
	private function makeKeyring(array $keys, string $activeKeyId): SecretsKeyring
	{
		return new SecretsKeyring($keys, $activeKeyId);
	}

	public function testGenerateCanonicalizeAndDecryptRoundTrip(): void
	{
		$key1 = base64_encode(random_bytes(32));
		$keyring = $this->makeKeyring(['k1' => $key1], 'k1');
		$service = new LicenseKeyService($keyring);

		$generated = $service->generate(siteId: 1, policyId: 42, prefix: 'pro');
		self::assertMatchesRegularExpression('/^PRO-[0-9A-HJKMNP-TV-Z]{4}(-[0-9A-HJKMNP-TV-Z]{4}){4}$/', $generated['rawKey']);
		self::assertSame('k1', $generated['hashKeyId']);
		self::assertSame('k1', $generated['encryptionKeyId']);
		self::assertSame(substr($generated['canonicalKey'], -4), $generated['keyLast4']);

		$decrypted = $service->decryptLicenseKey(1, 42, $generated['encryptionKeyId'], $generated['keyCiphertext']);
		self::assertSame($generated['rawKey'], $decrypted);

		// Wrong AAD (different site/policy) must fail authentication
		$this->expectException(\UnexpectedValueException::class);
		$service->decryptLicenseKey(2, 42, $generated['encryptionKeyId'], $generated['keyCiphertext']);
	}

	public function testCanonicalizationNormalizesCrockfordAmbiguities(): void
	{
		$keyring = $this->makeKeyring(['k1' => base64_encode(random_bytes(32))], 'k1');
		$service = new LicenseKeyService($keyring);

		self::assertSame('PR0110AB', $service->canonicalize(' pr-o i l o -ab '));
	}

	public function testKeyringRotationPreservesCandidateLookupHashes(): void
	{
		$k1 = base64_encode(random_bytes(32));
		$k2 = base64_encode(random_bytes(32));

		$oldService = new LicenseKeyService($this->makeKeyring(['k1' => $k1], 'k1'));
		$generated = $oldService->generate(siteId: 7, policyId: 1, prefix: 'APP');

		$rotatedService = new LicenseKeyService($this->makeKeyring(['k1' => $k1, 'k2' => $k2], 'k2'));
		$candidates = $rotatedService->candidateLicenseKeyHashes(siteId: 7, rawKey: $generated['rawKey']);

		self::assertCount(2, $candidates);
		self::assertContains($generated['keyHash'], $candidates);
		self::assertNotSame($generated['keyHash'], $rotatedService->hashLicenseKey(7, $generated['rawKey']));

		// Decryption still works using stored encryption_key_id
		self::assertSame(
			$generated['rawKey'],
			$rotatedService->decryptLicenseKey(7, 1, $generated['encryptionKeyId'], $generated['keyCiphertext']),
		);
	}
}
