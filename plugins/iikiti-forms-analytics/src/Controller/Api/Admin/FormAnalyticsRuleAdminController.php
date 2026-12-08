<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsAnalytics\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\ConnectedAccounts\Analytics\AnalyticsSchemaChangedEvent;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Admin CRUD API for Form Analytics Rules; dispatches AnalyticsSchemaChangedEvent
 * whenever rules or custom event/parameter mappings change.
 */
#[AsController]
#[RequiresPlugin('iikiti-forms')]
#[RequiresPlugin('iikiti-forms-analytics')]
#[Route('/api/admin/plugins/iikiti-forms-analytics/rules')]
#[IsGranted('ROLE_SITE_MANAGER')]
final class FormAnalyticsRuleAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly AuditRecorder $audit,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_forms_analytics_rules_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT * FROM %s WHERE site_id = :siteId ORDER BY id DESC', $this->tableNames->resolve('form_analytics_rules')),
			['siteId' => $siteId],
		);

		return $this->json(['rules' => $rows]);
	}

	#[Route('', name: 'api_admin_forms_analytics_rules_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$payload = json_decode($request->getContent(), true);
		$payload = is_array($payload) ? $payload : [];

		$name = is_string($payload['name'] ?? null) && '' !== trim($payload['name']) ? mb_substr(trim($payload['name']), 0, 160) : 'Analytics Rule';
		$provider = in_array($payload['provider'] ?? null, ['ga4', 'gtm', 'both'], true) ? (string) $payload['provider'] : 'ga4';
		$scope = 'global' === ($payload['scope'] ?? null) ? 'global' : 'local';
		$eventMappings = is_array($payload['eventMappings'] ?? null) ? $payload['eventMappings'] : [];

		$id = (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, scope, owner_form_id, name, provider, enabled, event_mappings, created_at, updated_at)
				 VALUES (:siteId, :scope, :ownerFormId, :name, :provider, :enabled, :mappings, NOW(), NOW()) RETURNING id',
				$this->tableNames->resolve('form_analytics_rules'),
			),
			[
				'siteId' => $siteId,
				'scope' => $scope,
				'ownerFormId' => is_numeric($payload['ownerFormId'] ?? null) ? (int) $payload['ownerFormId'] : null,
				'name' => $name,
				'provider' => $provider,
				'enabled' => false !== ($payload['enabled'] ?? true) ? 'true' : 'false',
				'mappings' => json_encode($eventMappings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
			],
		);

		$this->dispatchSchemaChanged($siteId, sprintf('Form analytics rule "%s" created', $name), $eventMappings);
		$this->audit->record(sprintf('Created form analytics rule "%s"', $name), 'form_analytics_rule_created', 'form_analytics_rules', $id, siteId: $siteId);

		return $this->json(['id' => $id, 'name' => $name, 'provider' => $provider], Response::HTTP_CREATED);
	}

	#[Route('/{id}', name: 'api_admin_forms_analytics_rules_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function delete(int $id): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$deleted = $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE id = :id AND site_id = :siteId', $this->tableNames->resolve('form_analytics_rules')),
			['id' => $id, 'siteId' => $siteId],
		);
		if (0 === $deleted) {
			return $this->json(['error' => 'Analytics rule not found.'], Response::HTTP_NOT_FOUND);
		}

		$this->dispatchSchemaChanged($siteId, sprintf('Form analytics rule #%d deleted', $id), []);
		$this->audit->record(sprintf('Deleted form analytics rule #%d', $id), 'form_analytics_rule_deleted', 'form_analytics_rules', $id, siteId: $siteId);

		return $this->json(['deleted' => true]);
	}

	/** @param array<mixed> $eventMappings */
	private function dispatchSchemaChanged(int $siteId, string $reason, array $eventMappings): void
	{
		$eventNames = [];
		foreach ($eventMappings as $k => $v) {
			if (is_array($v) && is_string($v['eventName'] ?? null) && '' !== trim($v['eventName'])) {
				$eventNames[] = trim($v['eventName']);
			} elseif (is_string($k) && '' !== trim($k)) {
				$eventNames[] = trim($k);
			}
		}

		$this->eventDispatcher->dispatch(
			new AnalyticsSchemaChangedEvent($siteId, 'iikiti_forms_analytics', $reason, array_values(array_unique($eventNames))),
			AnalyticsSchemaChangedEvent::NAME,
		);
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
