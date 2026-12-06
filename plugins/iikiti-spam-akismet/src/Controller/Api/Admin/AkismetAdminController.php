<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\SpamAkismet\Client\AkismetClient;
use iikiti\Extension\SpamAkismet\Spam\AkismetFormSpamLayer;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-spam-akismet')]
#[Route('/api/admin/plugins/iikiti-spam-akismet')]
#[IsGranted('ROLE_SITE_MANAGER')]
final class AkismetAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly EntityManagerInterface $entityManager,
		private readonly SecretsApi $secretsApi,
		private readonly AkismetClient $akismetClient,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/config', name: 'api_admin_akismet_config_get', methods: ['GET'])]
	public function getConfig(): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);

		return $this->json(['config' => $this->loadConfigArray($site, $siteId)]);
	}

	#[Route('/config', name: 'api_admin_akismet_config_update', methods: ['PUT'])]
	public function updateConfig(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);

		$decoded = json_decode($request->getContent(), true);
		if (!is_array($decoded)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$current = $this->loadConfigArray($site, $siteId);
		$enabled = array_key_exists('enabled', $decoded) ? (bool) $decoded['enabled'] : $current['enabled'];
		$blogUrl = $current['blogUrl'];
		if (array_key_exists('blogUrl', $decoded)) {
			if (null === $decoded['blogUrl'] || (is_string($decoded['blogUrl']) && '' === trim($decoded['blogUrl']))) {
				$blogUrl = null;
			} elseif (is_string($decoded['blogUrl'])) {
				$parsed = UriHelper::parseAbsoluteAuthorityUrl(trim($decoded['blogUrl']), ['http', 'https'], allowCredentials: false, maxLength: 512);
				if (null === $parsed) {
					return $this->json(['error' => 'Invalid blogUrl. Must be a valid http(s) URL without credentials.'], Response::HTTP_BAD_REQUEST);
				}
				$blogUrl = $parsed->toAsciiString();
			} else {
				return $this->json(['error' => 'Invalid blogUrl.'], Response::HTTP_BAD_REQUEST);
			}
		}
		$failMode = is_string($decoded['failMode'] ?? null) && in_array($decoded['failMode'], ['open', 'closed'], true) ? $decoded['failMode'] : $current['failMode'];
		$sendFeedback = array_key_exists('sendFeedback', $decoded) ? (bool) $decoded['sendFeedback'] : $current['sendFeedback'];
		$firewallStrike = array_key_exists('firewallStrikeOnFail', $decoded) ? (bool) $decoded['firewallStrikeOnFail'] : $current['firewallStrikeOnFail'];
		$testMode = array_key_exists('testMode', $decoded) ? (bool) $decoded['testMode'] : $current['testMode'];

		$keyChanged = false;
		if (true === ($decoded['clearApiKey'] ?? false)) {
			$this->secretsApi->delete($site, AkismetFormSpamLayer::SECRET_KEY_NAME);
			$this->entityManager->flush();
			$keyChanged = true;
		} elseif (is_string($decoded['apiKey'] ?? null) && '' !== trim($decoded['apiKey'])) {
			$apiKey = trim($decoded['apiKey']);
			try {
				$this->secretsApi->set($site, AkismetFormSpamLayer::SECRET_KEY_NAME, $apiKey);
				$this->entityManager->flush();
				$keyChanged = true;
			} finally {
				sodium_memzero($apiKey);
			}
		}

		$table = $this->tableNames->resolve('akismet_site_configs');
		$resetVerifiedClause = $keyChanged ? ', last_verified_at = NULL' : '';
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (site_id, enabled, blog_url, fail_mode, send_feedback, firewall_strike_on_fail, test_mode, updated_at) '.
				'VALUES (:siteId, :enabled, :blogUrl, :failMode, :sendFeedback, :firewallStrike, :testMode, NOW()) '.
				'ON CONFLICT (site_id) DO UPDATE SET '.
				'enabled = EXCLUDED.enabled, blog_url = EXCLUDED.blog_url, fail_mode = EXCLUDED.fail_mode, '.
				'send_feedback = EXCLUDED.send_feedback, firewall_strike_on_fail = EXCLUDED.firewall_strike_on_fail, '.
				'test_mode = EXCLUDED.test_mode%s, updated_at = NOW()',
				$table,
				$resetVerifiedClause,
			),
			[
				'siteId' => $siteId,
				'enabled' => $enabled ? 'true' : 'false',
				'blogUrl' => $blogUrl,
				'failMode' => $failMode,
				'sendFeedback' => $sendFeedback ? 'true' : 'false',
				'firewallStrike' => $firewallStrike ? 'true' : 'false',
				'testMode' => $testMode ? 'true' : 'false',
			],
		);

		$this->audit->record(
			sprintf('Updated Akismet spam protection configuration for site #%d', $siteId),
			'akismet_config_updated',
			'akismet_site_configs',
			$siteId,
			details: ['enabled' => $enabled, 'fail_mode' => $failMode],
			siteId: $siteId,
		);

		return $this->json(['config' => $this->loadConfigArray($site, $siteId)]);
	}

	#[Route('/verify', name: 'api_admin_akismet_verify', methods: ['POST'])]
	public function verify(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		$decoded = json_decode($request->getContent(), true);
		$payload = is_array($decoded) ? $decoded : [];

		$usingCandidateKey = is_string($payload['apiKey'] ?? null) && '' !== trim($payload['apiKey']);
		$apiKey = $usingCandidateKey ?
			trim($payload['apiKey']) :
			$this->secretsApi->get($site, AkismetFormSpamLayer::SECRET_KEY_NAME);

		if (!is_string($apiKey) || '' === $apiKey) {
			return $this->json(['valid' => false, 'error' => 'No Akismet API key configured.'], Response::HTTP_BAD_REQUEST);
		}

		$current = $this->loadConfigArray($site, $siteId);
		if (is_string($payload['blogUrl'] ?? null) && '' !== trim($payload['blogUrl'])) {
			$parsed = UriHelper::parseAbsoluteAuthorityUrl(trim($payload['blogUrl']), ['http', 'https'], allowCredentials: false, maxLength: 512);
			if (null === $parsed) {
				sodium_memzero($apiKey);

				return $this->json(['valid' => false, 'error' => 'Invalid blogUrl.'], Response::HTTP_BAD_REQUEST);
			}
			$blogUrl = $parsed->toAsciiString();
		} else {
			$blogUrl = $current['blogUrl'] ?? $request->getSchemeAndHttpHost();
		}

		try {
			$result = $this->akismetClient->verifyKey($apiKey, $blogUrl);
		} finally {
			sodium_memzero($apiKey);
		}

		$lastVerifiedAt = $current['lastVerifiedAt'];
		if ($result['valid'] && !$usingCandidateKey) {
			$table = $this->tableNames->resolve('akismet_site_configs');
			$this->connection->executeStatement(
				sprintf(
					'INSERT INTO %s (site_id, last_verified_at, updated_at) VALUES (:siteId, NOW(), NOW()) '.
					'ON CONFLICT (site_id) DO UPDATE SET last_verified_at = NOW(), updated_at = NOW()',
					$table,
				),
				['siteId' => $siteId],
			);
			$lastVerifiedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		}

		$this->audit->record(
			sprintf('Verified Akismet API key for site #%d (%s)', $siteId, $result['valid'] ? 'valid' : 'invalid'),
			'akismet_key_verified',
			'akismet_site_configs',
			$siteId,
			details: ['valid' => $result['valid'], 'stored_key' => !$usingCandidateKey],
			siteId: $siteId,
		);

		return $this->json([
			'valid' => $result['valid'],
			'debugHelp' => $result['debugHelp'],
			'lastVerifiedAt' => $lastVerifiedAt,
		]);
	}

	/**
	 * @return array{enabled:bool,blogUrl:?string,failMode:string,sendFeedback:bool,firewallStrikeOnFail:bool,testMode:bool,hasApiKey:bool,lastVerifiedAt:?string}
	 */
	private function loadConfigArray(Site $site, int $siteId): array
	{
		$table = $this->tableNames->resolve('akismet_site_configs');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT enabled, blog_url, fail_mode, send_feedback, firewall_strike_on_fail, test_mode, last_verified_at FROM %s WHERE site_id = :siteId LIMIT 1', $table),
			['siteId' => $siteId],
		);

		$hasApiKey = $this->secretsApi->has($site, AkismetFormSpamLayer::SECRET_KEY_NAME);

		if (false === $row) {
			return [
				'enabled' => false,
				'blogUrl' => null,
				'failMode' => 'open',
				'sendFeedback' => true,
				'firewallStrikeOnFail' => true,
				'testMode' => false,
				'hasApiKey' => $hasApiKey,
				'lastVerifiedAt' => null,
			];
		}

		return [
			'enabled' => filter_var($row['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
			'blogUrl' => is_string($row['blog_url'] ?? null) ? $row['blog_url'] : null,
			'failMode' => 'closed' === ($row['fail_mode'] ?? 'open') ? 'closed' : 'open',
			'sendFeedback' => filter_var($row['send_feedback'] ?? true, FILTER_VALIDATE_BOOLEAN),
			'firewallStrikeOnFail' => filter_var($row['firewall_strike_on_fail'] ?? true, FILTER_VALIDATE_BOOLEAN),
			'testMode' => filter_var($row['test_mode'] ?? false, FILTER_VALIDATE_BOOLEAN),
			'hasApiKey' => $hasApiKey,
			'lastVerifiedAt' => is_string($row['last_verified_at'] ?? null) ? $row['last_verified_at'] : null,
		];
	}

	private function requireCurrentSiteAccess(): ?JsonResponse
	{
		$user = $this->getUser();
		$site = SiteRegistry::getCurrent();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}
}
