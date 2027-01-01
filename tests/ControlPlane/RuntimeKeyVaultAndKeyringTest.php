<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ControlPlane;

use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\ControlPlane\Crypto\RuntimeKeyVault;
use iikiti\CMS\Secrets\SecretsKeyring;
use PHPUnit\Framework\TestCase;

final class RuntimeKeyVaultAndKeyringTest extends TestCase
{
	public function testKeyringSignEncapsulatesSecretKeyAndVerifies(): void
	{
		$kp = ControlPlaneSigningKeyring::generateKeypair('k1');
		$keyring = new ControlPlaneSigningKeyring(['k1' => $kp['secretKeyBase64']], 'k1');

		$signed = $keyring->sign('hello-world');
		self::assertSame('k1', $signed['kid']);

		$sig = base64_decode($signed['signature'], true);
		$pk = base64_decode($keyring->getPublicKeyBase64('k1'), true);
		self::assertIsString($sig);
		self::assertIsString($pk);
		self::assertTrue(sodium_crypto_sign_verify_detached($sig, 'hello-world', $pk));
	}

	public function testRuntimeKeyVaultSealsAndUnsealsAndRejectsTampering(): void
	{
		$masterKey = base64_encode(random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES));
		$secretsKeyring = new SecretsKeyring(['k1' => $masterKey], 'k1');
		$vault = new RuntimeKeyVault($secretsKeyring);

		$sealed = $vault->seal('ed-secret-b64', 'x-secret-b64');
		self::assertStringStartsWith('k1:v1.', $sealed);

		$unsealed = $vault->unseal($sealed);
		self::assertSame('ed-secret-b64', $unsealed['ed25519']);
		self::assertSame('x-secret-b64', $unsealed['x25519']);

		$this->expectException(\UnexpectedValueException::class);
		$vault->unseal($sealed.'tamper');
	}
}
