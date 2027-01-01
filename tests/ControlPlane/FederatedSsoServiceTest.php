<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ControlPlane;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\ControlPlane\Auth\FederatedSsoService;
use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\ControlPlane\Transport\NonceReplayGuard;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use PHPUnit\Framework\TestCase;

final class FederatedSsoServiceTest extends TestCase
{
	public function testRoleMappingAllowlistStripsCrossSiteAndPrivilegedRoles(): void
	{
		$kp = ControlPlaneSigningKeyring::generateKeypair('k1');
		$conn = $this->createStub(Connection::class);
		$tables = new DatabaseTableNameResolver($conn);
		$service = new FederatedSsoService(
			$conn,
			$tables,
			new ControlPlaneSigningKeyring(['k1' => $kp['secretKeyBase64']], 'k1'),
			new NonceReplayGuard($conn, $tables),
			$this->createStub(AuditRecorder::class),
		);

		$mapped = $service->mapToSiteScopedRoles([
			'ROLE_SUPER_ADMIN',
			'ROLE_SYSTEM',
			'ROLE_SITE_2_MANAGER',
			'ROLE_PLUGIN_FOO_ADMIN',
			'ROLE_EDITOR',
		]);

		self::assertSame(['ROLE_ADMIN', 'ROLE_EDITOR'], $mapped);
	}

	public function testVerifyAssertionRejectsExpiredFutureOrReplayedJti(): void
	{
		$kp = ControlPlaneSigningKeyring::generateKeypair('k1');
		$keyring = new ControlPlaneSigningKeyring(['k1' => $kp['secretKeyBase64']], 'k1');
		$conn = $this->createMock(Connection::class);
		$conn->expects(self::exactly(2))->method('executeStatement')->willReturnOnConsecutiveCalls(1, 0);
		$tables = new DatabaseTableNameResolver($conn);
		$service = new FederatedSsoService(
			$conn,
			$tables,
			$keyring,
			new NonceReplayGuard($conn, $tables),
			$this->createStub(AuditRecorder::class),
		);

		$now = 1_767_260_000;
		$payloadB64 = base64_encode(json_encode([
			'jti' => '01950000-0000-7000-8000-000000000099',
			'aud' => 'rt-1',
			'iat' => $now,
			'exp' => $now + 60,
			'sub' => 'user-1',
			'roles' => ['ROLE_ADMIN'],
		], JSON_THROW_ON_ERROR));
		$signed = $keyring->sign(FederatedSsoService::ASSERTION_DOMAIN.$payloadB64);

		// First consume succeeds; replay with same jti fails.
		self::assertNotNull($service->verifyAssertionPayloadOnRuntime($payloadB64, $signed['signature'], 'k1', 'rt-1', ['k1' => $kp['publicKeyBase64']], $now));
		self::assertNull($service->verifyAssertionPayloadOnRuntime($payloadB64, $signed['signature'], 'k1', 'rt-1', ['k1' => $kp['publicKeyBase64']], $now));
		// Expired fails.
		self::assertNull($service->verifyAssertionPayloadOnRuntime($payloadB64, $signed['signature'], 'k1', 'rt-1', ['k1' => $kp['publicKeyBase64']], $now + 120));
		// Future iat fails.
		self::assertNull($service->verifyAssertionPayloadOnRuntime($payloadB64, $signed['signature'], 'k1', 'rt-1', ['k1' => $kp['publicKeyBase64']], $now - 120));
	}
}
