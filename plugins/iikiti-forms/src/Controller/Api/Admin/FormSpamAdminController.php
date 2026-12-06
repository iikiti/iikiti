<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Forms\Spam\DefaultSpamPhrases;
use iikiti\Extension\Forms\Spam\FormSpamConfigResolver;
use iikiti\Extension\Forms\Spam\FormSpamIdentifierService;
use iikiti\Extension\Forms\Spam\FormSpamPipeline;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-forms')]
#[Route('/api/admin/plugins/iikiti-forms/spam')]
#[IsGranted('ROLE_SITE_MANAGER')]
final class FormSpamAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly FormSpamConfigResolver $configResolver,
		private readonly FormSpamPipeline $spamPipeline,
		private readonly FormSpamIdentifierService $identifierService,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/settings', name: 'api_admin_forms_spam_settings_get', methods: ['GET'])]
	public function getSettings(): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$idTable = $this->tableNames->resolve('form_spam_identifiers');

		$counts = ['email' => 0, 'phone' => 0];
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT kind, COUNT(*) AS cnt FROM %s WHERE site_id = :siteId GROUP BY kind', $idTable),
			['siteId' => $siteId],
		);
		foreach ($rows as $row) {
			$k = (string) ($row['kind'] ?? '');
			if (isset($counts[$k])) {
				$counts[$k] = (int) $row['cnt'];
			}
		}

		return $this->json([
			'settings' => $this->configResolver->getSiteDefaults($siteId),
			'defaultPhrases' => DefaultSpamPhrases::PHRASES,
			'layers' => $this->spamPipeline->describeLayers($siteId),
			'identifierCounts' => $counts,
		]);
	}

	#[Route('/settings', name: 'api_admin_forms_spam_settings_update', methods: ['PUT'])]
	public function updateSettings(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$decoded = json_decode($request->getContent(), true);
		if (!is_array($decoded)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$current = $this->configResolver->getSiteDefaults($siteId);
		$sanitized = $this->sanitizeSettings($current, $decoded);

		$settingsTable = $this->tableNames->resolve('form_site_settings');
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (site_id, default_spam_config, updated_at) VALUES (:siteId, :cfg::jsonb, NOW()) '.
				'ON CONFLICT (site_id) DO UPDATE SET default_spam_config = EXCLUDED.default_spam_config, updated_at = NOW()',
				$settingsTable,
			),
			[
				'siteId' => $siteId,
				'cfg' => json_encode($sanitized, JSON_THROW_ON_ERROR),
			],
		);

		$this->audit->record(
			sprintf('Updated site-wide form spam settings for site #%d', $siteId),
			'form_spam_settings_updated',
			'form_site_settings',
			$siteId,
			siteId: $siteId,
		);

		return $this->json(['settings' => $sanitized]);
	}

	#[Route('/identifiers', name: 'api_admin_forms_spam_identifiers_list', methods: ['GET'])]
	public function listIdentifiers(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$limit = max(1, min(100, $request->query->getInt('limit', 50)));
		$offset = max(0, $request->query->getInt('offset', 0));
		$kind = $request->query->getString('kind');

		$idTable = $this->tableNames->resolve('form_spam_identifiers');
		$linkTable = $this->tableNames->resolve('form_spam_identifier_submissions');

		$where = 'i.site_id = :siteId';
		$params = ['siteId' => $siteId];
		if (in_array($kind, [FormSpamIdentifierService::KIND_EMAIL, FormSpamIdentifierService::KIND_PHONE], true)) {
			$where .= ' AND i.kind = :kind';
			$params['kind'] = $kind;
		}

		$total = (int) $this->connection->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s i WHERE %s', $idTable, $where),
			$params,
		);

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT i.id, i.kind, i.masked_hint, i.source, i.hit_count, i.last_matched_at, i.created_at, '.
				'(SELECT COUNT(*) FROM %s l WHERE l.identifier_id = i.id) AS linked_submissions '.
				'FROM %s i WHERE %s ORDER BY i.updated_at DESC LIMIT %d OFFSET %d',
				$linkTable,
				$idTable,
				$where,
				$limit,
				$offset,
			),
			$params,
		);

		$items = array_map(static fn (array $r): array => [
			'id' => (int) $r['id'],
			'kind' => (string) $r['kind'],
			'maskedHint' => is_string($r['masked_hint'] ?? null) ? $r['masked_hint'] : null,
			'source' => (string) $r['source'],
			'hitCount' => (int) $r['hit_count'],
			'linkedSubmissions' => (int) $r['linked_submissions'],
			'lastMatchedAt' => $r['last_matched_at'],
			'createdAt' => $r['created_at'],
		], $rows);

		return $this->json(['identifiers' => $items, 'total' => $total]);
	}

	#[Route('/identifiers', name: 'api_admin_forms_spam_identifiers_add', methods: ['POST'])]
	public function addIdentifier(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$decoded = json_decode($request->getContent(), true);
		if (!is_array($decoded)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$kind = is_string($decoded['kind'] ?? null) ? strtolower(trim($decoded['kind'])) : '';
		$value = is_string($decoded['value'] ?? null) ? trim($decoded['value']) : '';

		try {
			$entry = $this->identifierService->addManual($siteId, $kind, $value);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		$this->audit->record(
			sprintf('Added manual spam %s identifier (%s)', $entry['kind'], $entry['maskedHint']),
			'form_spam_identifier_added',
			'form_spam_identifiers',
			$entry['id'],
			siteId: $siteId,
		);

		return $this->json(['identifier' => $entry], Response::HTTP_CREATED);
	}

	#[Route('/identifiers/{id}', name: 'api_admin_forms_spam_identifiers_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function deleteIdentifier(int $id): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$idTable = $this->tableNames->resolve('form_spam_identifiers');

		$deleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE id = :id AND site_id = :siteId', $idTable),
			['id' => $id, 'siteId' => $siteId],
		);
		if (0 === $deleted) {
			return $this->json(['error' => 'Spam identifier not found.'], Response::HTTP_NOT_FOUND);
		}

		$this->audit->record(
			sprintf('Removed form spam identifier #%d', $id),
			'form_spam_identifier_removed',
			'form_spam_identifiers',
			$id,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	/**
	 * @param array<string,mixed> $current
	 * @param array<string,mixed> $input
	 *
	 * @return array<string,mixed>
	 */
	private function sanitizeSettings(array $current, array $input): array
	{
		$boolKeys = [
			'firewallStrikesEnabled',
			'honeypotEnabled',
			'timeTrapEnabled',
			'duplicateCheckEnabled',
			'knownSpammerCheckEnabled',
			'contentHeuristicsEnabled',
			'defaultPhrasesEnabled',
			'keywordCheckEnabled',
			'linkCheckEnabled',
			'inheritSiteKeywords',
		];
		foreach ($boolKeys as $key) {
			if (array_key_exists($key, $input)) {
				$current[$key] = (bool) $input[$key];
			}
		}

		$intBounds = [
			'spamThreshold' => [1, 500],
			'knownSpammerScore' => [1, 500],
			'defaultPhraseScore' => [1, 500],
			'maxLinks' => [0, 50],
		];
		foreach ($intBounds as $key => [$min, $max]) {
			if (isset($input[$key]) && is_numeric($input[$key])) {
				$current[$key] = max($min, min($max, (int) $input[$key]));
			}
		}

		foreach (['blockedKeywords', 'allowedKeywords'] as $listKey) {
			if (isset($input[$listKey]) && is_array($input[$listKey])) {
				$clean = [];
				foreach ($input[$listKey] as $item) {
					if (is_string($item) && '' !== trim($item)) {
						$clean[] = mb_substr(trim($item), 0, 200);
					}
				}
				$current[$listKey] = array_slice(array_values(array_unique($clean)), 0, 500);
			}
		}

		return $current;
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
