<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Enrollment;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Manages single-use enrollment tokens, runtime key registration, heartbeats,
 * and revocation on the Control Plane.
 */
final readonly class EnrollmentService
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ControlPlaneSigningKeyring $signingKeyring,
		private AuditRecorder $auditRecorder,
		private ?RuntimeModeContext $runtimeMode = null,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
	) {
	}

	/**
	 * @return array{token: string, expiresAt: string, siteUuid: string}
	 */
	public function createEnrollmentToken(int $siteId, ?int $createdByUserId = null, int $ttlSeconds = 900): array
	{
		$lookupTable = $this->tableNames->resolve('object_lookup');
		$siteUuid = $this->connection->fetchOne(
			sprintf("SELECT uuid FROM %s WHERE id = :id AND type = 'site'", $lookupTable),
			['id' => $siteId],
		);
		if (!is_string($siteUuid) || '' === $siteUuid) {
			throw new \InvalidArgumentException(sprintf('Site %d does not exist.', $siteId));
		}

		$plainToken = 'ikcp_'.bin2hex(random_bytes(32));
		$tokenHash = hash('sha256', $plainToken);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d seconds', max(60, min(3600, $ttlSeconds))));

		$tokensTable = $this->tableNames->resolve('cp_enrollment_tokens');
		$this->connection->insert($tokensTable, [
			'site_id' => $siteId,
			'token_hash' => $tokenHash,
			'expires_at' => $expiresAt->format('Y-m-d H:i:sP'),
			'created_by_user_id' => $createdByUserId,
			'created_at' => $now->format('Y-m-d H:i:sP'),
		]);

		return [
			'token' => $plainToken,
			'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
			'siteUuid' => $siteUuid,
		];
	}

	/**
	 * @return array{runtimeUuid: string, siteUuid: string, controlPlanePublicKeys: array<string, string>, pluginPolicyMode: string}
	 */
	public function completeEnrollment(
		#[\SensitiveParameter]
		string $plainToken,
		string $baseUrl,
		string $ed25519PublicKeyBase64,
		string $x25519PublicKeyBase64,
		?string $iikitiVersion = null,
		?string $schemaVersion = null,
	): array {
		$isProd = 'prod' === strtolower($this->environment);
		$allowedSchemes = $isProd ? ['https'] : ['http', 'https'];
		$parsedUrl = UriHelper::parseAbsoluteAuthorityUrl($baseUrl, $allowedSchemes, allowCredentials: false, allowQuery: false, allowFragment: false);
		$origin = null !== $parsedUrl ? UriHelper::extractOrigin($baseUrl) : null;
		if (null === $parsedUrl || null === $origin) {
			throw new \InvalidArgumentException(sprintf('Invalid Site Runtime origin URL "%s" (HTTPS required in prod; query/fragment disallowed).', $baseUrl));
		}

		$host = strtolower($parsedUrl->getAsciiHost() ?? '');
		if (null !== $this->runtimeMode && ($isProd || $this->runtimeMode->isControlPlane())) {
			$allowedHosts = $this->runtimeMode->getAllowedRuntimeHosts();
			if ([] === $allowedHosts || !in_array($host, $allowedHosts, true)) {
				throw new \InvalidArgumentException(sprintf('Site Runtime host "%s" is not allowed by CONTROL_PLANE_ALLOWED_RUNTIME_HOSTS.', $host));
			}
		}
		$canonicalBaseUrl = rtrim($origin, '/');

		$edPk = base64_decode($ed25519PublicKeyBase64, true);
		$xPk = base64_decode($x25519PublicKeyBase64, true);
		if (
			false === $edPk || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen($edPk) ||
			false === $xPk || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen($xPk)
		) {
			throw new \InvalidArgumentException('Invalid Ed25519 or X25519 public key.');
		}

		$tokenHash = hash('sha256', trim($plainToken));
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$nowSql = $now->format('Y-m-d H:i:sP');

		$tokensTable = $this->tableNames->resolve('cp_enrollment_tokens');
		$lookupTable = $this->tableNames->resolve('object_lookup');
		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');

		$result = $this->connection->transactional(function () use (
			$tokensTable,
			$lookupTable,
			$runtimesTable,
			$tokenHash,
			$nowSql,
			$canonicalBaseUrl,
			$ed25519PublicKeyBase64,
			$x25519PublicKeyBase64,
			$iikitiVersion,
			$schemaVersion,
		): array {
			$tokenRow = $this->connection->fetchAssociative(
				sprintf('SELECT id, site_id, expires_at, consumed_at FROM %s WHERE token_hash = :hash FOR UPDATE', $tokensTable),
				['hash' => $tokenHash],
			);
			if (!is_array($tokenRow)) {
				throw new \RuntimeException('Enrollment token is invalid.');
			}
			if (null !== $tokenRow['consumed_at']) {
				throw new \RuntimeException('Enrollment token has already been used.');
			}
			if (new \DateTimeImmutable((string) $tokenRow['expires_at']) < new \DateTimeImmutable($nowSql)) {
				throw new \RuntimeException('Enrollment token has expired.');
			}

			$siteId = (int) $tokenRow['site_id'];
			$siteUuid = (string) $this->connection->fetchOne(
				sprintf('SELECT uuid FROM %s WHERE id = :id', $lookupTable),
				['id' => $siteId],
			);
			if ('' === $siteUuid) {
				throw new \RuntimeException('Target site no longer exists.');
			}

			$runtimeUuid = Uuid::v7()->toRfc4122();
			$this->connection->update($tokensTable, ['consumed_at' => $nowSql], ['id' => (int) $tokenRow['id']]);

			$existingId = $this->connection->fetchOne(
				sprintf('SELECT id FROM %s WHERE site_uuid = :siteUuid', $runtimesTable),
				['siteUuid' => $siteUuid],
			);
			if (false !== $existingId) {
				$commandsTable = $this->tableNames->resolve('cp_runtime_commands');
				$this->connection->executeStatement(
					sprintf("UPDATE %s SET status = 'cancelled', last_error = 'Cancelled due to runtime re-enrollment.', acked_at = :now WHERE runtime_id = :runtimeId AND status = 'pending'", $commandsTable),
					['now' => $nowSql, 'runtimeId' => (int) $existingId],
				);
				$this->connection->update($runtimesTable, [
					'runtime_uuid' => $runtimeUuid,
					'base_url' => $canonicalBaseUrl,
					'ed25519_public_key' => $ed25519PublicKeyBase64,
					'previous_ed25519_public_key' => null,
					'x25519_public_key' => $x25519PublicKeyBase64,
					'status' => 'active',
					'plugin_policy_mode' => 'managed',
					'iikiti_version' => $iikitiVersion,
					'schema_version' => $schemaVersion,
					'last_heartbeat_at' => $nowSql,
					'updated_at' => $nowSql,
				], ['id' => (int) $existingId]);
			} else {
				$this->connection->insert($runtimesTable, [
					'site_id' => $siteId,
					'site_uuid' => $siteUuid,
					'runtime_uuid' => $runtimeUuid,
					'base_url' => $canonicalBaseUrl,
					'ed25519_public_key' => $ed25519PublicKeyBase64,
					'x25519_public_key' => $x25519PublicKeyBase64,
					'status' => 'active',
					'plugin_policy_mode' => 'managed',
					'iikiti_version' => $iikitiVersion,
					'schema_version' => $schemaVersion,
					'last_heartbeat_at' => $nowSql,
					'last_settings_version' => 0,
					'created_at' => $nowSql,
					'updated_at' => $nowSql,
				]);
			}

			return [
				'siteId' => $siteId,
				'siteUuid' => $siteUuid,
				'runtimeUuid' => $runtimeUuid,
				'controlPlanePublicKeys' => $this->signingKeyring->exportPublicKeysBase64(),
				'pluginPolicyMode' => 'managed',
			];
		});

		$this->auditRecorder->record(
			summary: sprintf('Enrolled remote Site Runtime "%s" for site UUID "%s".', $result['runtimeUuid'], $result['siteUuid']),
			action: 'runtime_enrolled',
			objectType: 'site',
			objectId: $result['siteId'],
			details: [
				'runtime_uuid' => $result['runtimeUuid'],
				'site_uuid' => $result['siteUuid'],
				'base_url' => rtrim($baseUrl, '/'),
			],
			actorType: 'system',
			siteId: $result['siteId'],
		);

		return [
			'runtimeUuid' => $result['runtimeUuid'],
			'siteUuid' => $result['siteUuid'],
			'controlPlanePublicKeys' => $result['controlPlanePublicKeys'],
			'pluginPolicyMode' => $result['pluginPolicyMode'],
		];
	}

	public function revokeRuntime(int $runtimeId, ?int $actorSiteId = null): void
	{
		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');
		$runtime = $this->connection->fetchAssociative(
			sprintf('SELECT id, site_id, runtime_uuid, site_uuid FROM %s WHERE id = :id', $runtimesTable),
			['id' => $runtimeId],
		);
		if (!is_array($runtime)) {
			throw new \InvalidArgumentException(sprintf('Runtime %d not found.', $runtimeId));
		}

		$nowSql = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$this->connection->update($runtimesTable, [
			'status' => 'revoked',
			'previous_ed25519_public_key' => null,
			'updated_at' => $nowSql,
		], ['id' => $runtimeId]);

		$this->auditRecorder->record(
			summary: sprintf('Revoked remote Site Runtime "%s".', (string) $runtime['runtime_uuid']),
			action: 'runtime_revoked',
			objectType: 'site',
			objectId: (int) $runtime['site_id'],
			details: [
				'runtime_id' => $runtimeId,
				'runtime_uuid' => (string) $runtime['runtime_uuid'],
				'site_uuid' => (string) $runtime['site_uuid'],
			],
			siteId: $actorSiteId ?? (int) $runtime['site_id'],
		);
	}
}
