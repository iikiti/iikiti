<?php

declare(strict_types=1);

namespace iikiti\Extension\MarketingAttribution\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\MarketingAttribution\Service\AttributionSourceClassifier;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin API for Marketing Attribution parameters (built-in non-deletable + custom).
 */
#[AsController]
#[RequiresPlugin('iikiti-marketing-attribution')]
#[Route('/api/admin/plugins/iikiti-marketing-attribution/parameters')]
#[IsGranted('ROLE_EDITOR')]
final class AttributionAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_attribution_params_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$this->ensureBuiltinsSeeded($siteId);
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT * FROM %s WHERE site_id = :siteId ORDER BY is_builtin DESC, category ASC, param_key ASC', $this->tableNames->resolve('attribution_parameters')),
			['siteId' => $siteId],
		);

		return $this->json(['parameters' => $rows]);
	}

	#[Route('', name: 'api_admin_attribution_params_create', methods: ['POST'])]
	public function createCustom(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$payload = json_decode($request->getContent(), true);
		$paramKey = is_array($payload) && is_string($payload['paramKey'] ?? null) ? trim($payload['paramKey']) : '';
		$label = is_array($payload) && is_string($payload['label'] ?? null) && '' !== trim($payload['label']) ? mb_substr(trim($payload['label']), 0, 120) : $paramKey;
		if (1 !== preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $paramKey)) {
			return $this->json(['error' => 'Invalid parameter key. Use 1–64 letters, numbers, underscores, or hyphens.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$id = (int) $this->connection->fetchOne(
			sprintf(
				"INSERT INTO %s (site_id, param_key, label, category, is_builtin, enabled, created_at, updated_at)
				 VALUES (:siteId, :key, :label, 'custom', FALSE, TRUE, NOW(), NOW()) RETURNING id",
				$this->tableNames->resolve('attribution_parameters'),
			),
			['siteId' => $siteId, 'key' => $paramKey, 'label' => $label],
		);
		$this->audit->record(sprintf('Added custom attribution parameter "%s"', $paramKey), 'attribution_config_updated', 'attribution_parameters', $id);

		return $this->json(['id' => $id, 'paramKey' => $paramKey, 'label' => $label, 'isBuiltin' => false, 'enabled' => true], Response::HTTP_CREATED);
	}

	#[Route('/{id}/enabled', name: 'api_admin_attribution_params_toggle', methods: ['PATCH'], requirements: ['id' => '\d+'])]
	public function toggleEnabled(int $id, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$payload = json_decode($request->getContent(), true);
		$enabled = is_array($payload) && filter_var($payload['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
		$updated = $this->connection->executeStatement(
			sprintf('UPDATE %s SET enabled = :enabled, updated_at = NOW() WHERE id = :id AND site_id = :siteId', $this->tableNames->resolve('attribution_parameters')),
			['enabled' => $enabled ? 'true' : 'false', 'id' => $id, 'siteId' => $siteId],
		);
		if (0 === $updated) {
			return $this->json(['error' => 'Parameter not found.'], Response::HTTP_NOT_FOUND);
		}
		$this->audit->record(sprintf('%s attribution parameter #%d', $enabled ? 'Enabled' : 'Disabled', $id), 'attribution_config_updated', 'attribution_parameters', $id);

		return $this->json(['id' => $id, 'enabled' => $enabled]);
	}

	#[Route('/{id}', name: 'api_admin_attribution_params_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function delete(int $id): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$table = $this->tableNames->resolve('attribution_parameters');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT id, param_key, is_builtin FROM %s WHERE id = :id AND site_id = :siteId LIMIT 1', $table),
			['id' => $id, 'siteId' => $siteId],
		);
		if (false === $row) {
			return $this->json(['error' => 'Parameter not found.'], Response::HTTP_NOT_FOUND);
		}
		if (filter_var($row['is_builtin'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
			return $this->json(['error' => 'Built-in attribution parameters cannot be deleted; disable them instead.'], Response::HTTP_CONFLICT);
		}
		$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id AND site_id = :siteId', $table), ['id' => $id, 'siteId' => $siteId]);
		$this->audit->record(sprintf('Deleted custom attribution parameter "%s"', (string) $row['param_key']), 'attribution_config_updated', 'attribution_parameters', $id);

		return $this->json(['deleted' => true]);
	}

	private function requireCurrentSiteAccess(): ?JsonResponse
	{
		$user = $this->getUser();
		$site = SiteRegistry::getCurrent();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_EDITOR', 'ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}

	private function ensureBuiltinsSeeded(int $siteId): void
	{
		if ($siteId <= 0) {
			return;
		}
		$table = $this->tableNames->resolve('attribution_parameters');
		foreach (AttributionSourceClassifier::BUILTIN_PARAMETERS as $p) {
			$this->connection->executeStatement(
				sprintf(
					'INSERT INTO %s (site_id, param_key, label, category, is_builtin, enabled, created_at, updated_at)
					 VALUES (:siteId, :key, :label, :cat, TRUE, TRUE, NOW(), NOW())
					 ON CONFLICT (site_id, param_key) DO NOTHING',
					$table,
				),
				['siteId' => $siteId, 'key' => $p['key'], 'label' => $p['label'], 'cat' => $p['category']],
			);
		}
	}
}
