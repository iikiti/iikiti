<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use iikiti\CMS\Content\Revision\CanonicalJson;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signs and verifies short-lived HMAC-SHA256 impact confirmation tokens
 * binding a dry-run report to a specific content type, schema version,
 * normalized schema hash, operations hash, and actor.
 */
final readonly class ImpactTokenSigner
{
	public const DEFAULT_TTL_SECONDS = 1800; // 30 minutes
	private const DOMAIN = 'iikiti.content_schema.impact';

	public function __construct(
		#[Autowire('%kernel.secret%')]
		private string $applicationSecret,
	) {
	}

	/**
	 * @param list<array<string, mixed>>    $normalizedSchema
	 * @param list<FieldMigrationOperation> $operations
	 */
	public function sign(
		int $contentTypeId,
		int $siteScope,
		int $expectedSchemaVersion,
		array $normalizedSchema,
		array $operations,
		int $userId,
		?int $now = null,
		int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
		string $rewriteReferences = 'none',
	): string {
		$issuedAt = $now ?? time();
		$exp = $issuedAt + max(1, $ttlSeconds);
		$payload = $this->buildPayload($contentTypeId, $siteScope, $expectedSchemaVersion, $normalizedSchema, $operations, $userId, $exp, $rewriteReferences);
		$encodedPayload = $this->base64UrlEncode($payload);
		$mac = $this->computeMac($payload);

		return $encodedPayload.'.'.$this->base64UrlEncode($mac);
	}

	/**
	 * @param list<array<string, mixed>>    $normalizedSchema
	 * @param list<FieldMigrationOperation> $operations
	 */
	public function verify(
		string $token,
		int $contentTypeId,
		int $siteScope,
		int $expectedSchemaVersion,
		array $normalizedSchema,
		array $operations,
		int $userId,
		?int $now = null,
		string $rewriteReferences = 'none',
	): bool {
		$parts = explode('.', $token);
		if (2 !== count($parts)) {
			return false;
		}

		$rawPayload = $this->base64UrlDecode($parts[0]);
		$rawMac = $this->base64UrlDecode($parts[1]);
		if (null === $rawPayload || null === $rawMac) {
			return false;
		}

		$decoded = json_decode($rawPayload, true);
		if (!is_array($decoded)) {
			return false;
		}

		$exp = is_int($decoded['exp'] ?? null) ? $decoded['exp'] : 0;
		$currentTime = $now ?? time();
		if ($exp < $currentTime) {
			return false;
		}

		$expectedPayload = $this->buildPayload($contentTypeId, $siteScope, $expectedSchemaVersion, $normalizedSchema, $operations, $userId, $exp, $rewriteReferences);
		if (!hash_equals($expectedPayload, $rawPayload)) {
			return false;
		}

		$expectedMac = $this->computeMac($expectedPayload);

		return hash_equals($expectedMac, $rawMac);
	}

	/**
	 * @param list<array<string, mixed>>    $normalizedSchema
	 * @param list<FieldMigrationOperation> $operations
	 */
	private function buildPayload(
		int $contentTypeId,
		int $siteScope,
		int $expectedSchemaVersion,
		array $normalizedSchema,
		array $operations,
		int $userId,
		int $exp,
		string $rewriteReferences = 'none',
	): string {
		// Exclude volatile wall-clock `deprecatedAt` so tokens stay valid across dry-run -> apply.
		$stableSchema = array_map(static function (array $field): array {
			unset($field['deprecatedAt']);

			return $field;
		}, $normalizedSchema);
		$schemaHash = hash('sha256', CanonicalJson::encode($stableSchema));
		$opsArray = array_map(static fn (FieldMigrationOperation $op): array => $op->toArray(), $operations);
		$opsHash = hash('sha256', CanonicalJson::encode($opsArray));

		return CanonicalJson::encode([
			'ctId' => $contentTypeId,
			'siteScope' => $siteScope,
			'expectedSchemaVersion' => $expectedSchemaVersion,
			'schemaHash' => $schemaHash,
			'opsHash' => $opsHash,
			'rewriteReferences' => $rewriteReferences,
			'userId' => $userId,
			'exp' => $exp,
		]);
	}

	private function computeMac(string $payload): string
	{
		$key = hash_hmac('sha256', self::DOMAIN, $this->applicationSecret, true);

		return hash_hmac('sha256', $payload, $key, true);
	}

	private function base64UrlEncode(string $bytes): string
	{
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}

	private function base64UrlDecode(string $encoded): ?string
	{
		if ('' === $encoded) {
			return null;
		}
		$padded = strtr($encoded, '-_', '+/');
		$mod = strlen($padded) % 4;
		if (0 !== $mod) {
			$padded .= str_repeat('=', 4 - $mod);
		}
		$decoded = base64_decode($padded, true);

		return false === $decoded ? null : $decoded;
	}
}
