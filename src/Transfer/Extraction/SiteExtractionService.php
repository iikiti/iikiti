<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Extraction;

use iikiti\CMS\Audit\AuditRecorder;

/**
 * Packages a self-contained site extraction bundle (content records with UUIDs,
 * global dependency closure, sanitized users, plugin manifest, and secret
 * entries) encrypted to the recipient X25519 key and signed with the source
 * instance's dedicated `INSTANCE_SIGNING_KEY`.
 */
final class SiteExtractionService
{
	public function __construct(
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @param array<string, mixed>       $site
	 * @param list<array<string, mixed>> $records
	 * @param list<array<string, mixed>> $globalDependencies
	 * @param list<array<string, mixed>> $rawUsers
	 * @param list<string>               $enabledPlugins
	 *
	 * @return array{bundlePath: string, userCount: int, recordCount: int, globalDependencyCount: int}
	 */
	public function extractToFile(
		string $outputPath,
		string $recipientPublicKey,
		#[\SensitiveParameter]
		string $instanceSigningKey,
		string $schemaVersion,
		array $site,
		array $records,
		array $globalDependencies,
		array $rawUsers,
		array $enabledPlugins,
	): array {
		$sanitizedUsers = [];
		foreach ($rawUsers as $user) {
			$clean = ExtractionUserSanitizer::sanitize($user);
			ExtractionUserSanitizer::assertNoLeakedAuthArtifacts($clean);
			$sanitizedUsers[] = $clean;
		}

		$payload = [
			'enabledPlugins' => array_values(array_unique($enabledPlugins)),
			'extractedAt' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
			'format' => 'iikiti-site-extract-v1',
			'globalDependencies' => $globalDependencies,
			'records' => $records,
			'schemaVersion' => $schemaVersion,
			'site' => $site,
			'users' => $sanitizedUsers,
		];

		$sealed = SiteExtractionBundleCrypto::sealAndSign($payload, $recipientPublicKey, $instanceSigningKey);
		$package = json_encode([
			'ciphertext' => base64_encode($sealed['ciphertext']),
			'envelope' => $sealed['envelope'],
		], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

		$dir = dirname($outputPath);
		if (!is_dir($dir) && !mkdir($dir, 0o700, true) && !is_dir($dir)) {
			throw new \RuntimeException(sprintf('Unable to create output directory "%s".', $dir));
		}
		if (false === file_put_contents($outputPath, $package)) {
			throw new \RuntimeException(sprintf('Unable to write extraction bundle to "%s".', $outputPath));
		}
		@chmod($outputPath, 0o600);

		$this->auditRecorder?->record(
			sprintf('Extracted site "%s" (%d records, %d global deps, %d users) to %s.', (string) ($site['uuid'] ?? 'unknown'), count($records), count($globalDependencies), count($sanitizedUsers), $outputPath),
			'site_extract',
			'site',
			null,
			null,
			['record_count' => count($records), 'global_deps' => count($globalDependencies), 'users' => count($sanitizedUsers)],
			[],
			null,
			'system',
		);

		return [
			'bundlePath' => $outputPath,
			'userCount' => count($sanitizedUsers),
			'recordCount' => count($records),
			'globalDependencyCount' => count($globalDependencies),
		];
	}
}
