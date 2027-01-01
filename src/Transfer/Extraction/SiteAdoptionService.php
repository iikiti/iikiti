<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Extraction;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;

/**
 * Verifies, opens, and validates a signed site extraction bundle against target
 * installation preconditions before producing a verification report.
 */
final class SiteAdoptionService
{
	public function __construct(
		private readonly SiteAdoptionGuard $guard = new SiteAdoptionGuard(),
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @param list<string> $installedPlugins
	 * @param list<string> $skipPlugins
	 *
	 * @return array{siteUuid: string, recordCount: int, globalDependencyCount: int, usersRequiringMfaReenrollment: list<string>, payload: array<string, mixed>}
	 */
	public function openAndValidate(
		string $bundlePath,
		string $sourceSigningPublicKey,
		string $recipientPublicKey,
		#[\SensitiveParameter]
		string $recipientPrivateKey,
		int $existingSiteCount,
		int $existingContentCount,
		array $installedPlugins,
		array $skipPlugins = [],
		string $targetSchemaVersion = '',
	): array {
		if (!is_file($bundlePath) || !is_readable($bundlePath)) {
			throw new \InvalidArgumentException(sprintf('Extraction bundle "%s" is missing or unreadable.', $bundlePath));
		}
		$raw = file_get_contents($bundlePath);
		if (false === $raw) {
			throw new \RuntimeException(sprintf('Unable to read extraction bundle "%s".', $bundlePath));
		}
		$package = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		if (!is_array($package) || !is_array($package['envelope'] ?? null) || !is_string($package['ciphertext'] ?? null)) {
			throw new \RuntimeException('Malformed extraction bundle package.');
		}
		$ciphertext = base64_decode($package['ciphertext'], true);
		if (false === $ciphertext) {
			throw new \RuntimeException('Malformed extraction bundle ciphertext encoding.');
		}

		$payload = SiteExtractionBundleCrypto::verifyAndOpen(
			$package['envelope'],
			$ciphertext,
			$sourceSigningPublicKey,
			$recipientPublicKey,
			$recipientPrivateKey,
		);

		$bundlePlugins = is_array($payload['enabledPlugins'] ?? null) ?
			array_values(array_filter($payload['enabledPlugins'], 'is_string')) :
			[];
		$sourceSchema = is_string($payload['schemaVersion'] ?? null) ? $payload['schemaVersion'] : '';

		$violations = $this->guard->checkPreconditions(
			$existingSiteCount,
			$existingContentCount,
			$bundlePlugins,
			$installedPlugins,
			$skipPlugins,
			$sourceSchema,
			$targetSchemaVersion,
		);
		if ([] !== $violations) {
			throw new \RuntimeException(implode(' ', $violations));
		}

		$mfaUsers = [];
		$users = is_array($payload['users'] ?? null) ? $payload['users'] : [];
		foreach ($users as $user) {
			if (is_array($user) && true === ($user['requires_mfa_reenrollment'] ?? false)) {
				$mfaUsers[] = (string) ($user['username'] ?? $user['email'] ?? 'unknown');
			}
		}

		$site = is_array($payload['site'] ?? null) ? $payload['site'] : [];
		$records = is_array($payload['records'] ?? null) ? $payload['records'] : [];
		$globalDeps = is_array($payload['globalDependencies'] ?? null) ? $payload['globalDependencies'] : [];
		$siteUuid = (string) ($site['uuid'] ?? 'unknown');

		$this->auditRecorder?->record(
			sprintf('Validated site extraction bundle for site "%s" (%d records, %d users requiring MFA re-enrollment).', $siteUuid, count($records), count($mfaUsers)),
			'site_adopt',
			'site',
			null,
			null,
			['site_uuid' => $siteUuid, 'record_count' => count($records), 'mfa_reenroll_count' => count($mfaUsers)],
			[],
			null,
			'system',
		);

		return [
			'siteUuid' => $siteUuid,
			'recordCount' => count($records),
			'globalDependencyCount' => count($globalDeps),
			'usersRequiringMfaReenrollment' => $mfaUsers,
			'payload' => $payload,
		];
	}

	/**
	 * Validates and materializes the extracted Site record (preserving its
	 * cross-environment UUID) into the target installation's database.
	 *
	 * @param list<string> $installedPlugins
	 * @param list<string> $skipPlugins
	 *
	 * @return array{siteId: int, siteUuid: string, recordCount: int, usersRequiringMfaReenrollment: list<string>}
	 */
	public function adoptAndMaterialize(
		EntityManagerInterface $entityManager,
		string $bundlePath,
		string $sourceSigningPublicKey,
		string $recipientPublicKey,
		#[\SensitiveParameter]
		string $recipientPrivateKey,
		int $existingSiteCount,
		int $existingContentCount,
		array $installedPlugins,
		array $skipPlugins = [],
		string $targetSchemaVersion = '',
	): array {
		$validated = $this->openAndValidate(
			$bundlePath,
			$sourceSigningPublicKey,
			$recipientPublicKey,
			$recipientPrivateKey,
			$existingSiteCount,
			$existingContentCount,
			$installedPlugins,
			$skipPlugins,
			$targetSchemaVersion,
		);

		$siteData = is_array($validated['payload']['site'] ?? null) ? $validated['payload']['site'] : [];
		$siteUuid = $validated['siteUuid'];

		$siteId = $entityManager->wrapInTransaction(static function () use ($entityManager, $siteData, $siteUuid): int {
			$site = new Site();
			if ('unknown' !== $siteUuid && '' !== $siteUuid) {
				$site->assignUuid($siteUuid);
			}
			$site->setDeploymentMode(Site::DEPLOYMENT_MODE_LOCAL);
			if (is_string($siteData['domain'] ?? null) && '' !== $siteData['domain']) {
				$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $siteData['domain']);
			}
			if (is_string($siteData['name'] ?? null) && '' !== $siteData['name']) {
				$site->setProperty('name', $siteData['name']);
			}
			$entityManager->persist($site);
			$entityManager->flush();

			return (int) ($site->getId() ?? 0);
		});

		return [
			'siteId' => $siteId,
			'siteUuid' => $siteUuid,
			'recordCount' => $validated['recordCount'],
			'usersRequiringMfaReenrollment' => $validated['usersRequiringMfaReenrollment'],
		];
	}
}
