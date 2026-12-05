<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\OutboundRegistry\OutboundChannelRegistrar;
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

/**
 * Global Admin API for tracking all registered email notifications, webhooks,
 * and third-party integrations across core and plugins, along with where they are assigned.
 */
#[AsController]
#[Route('/api/admin/outbound-registry')]
final class OutboundRegistryAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly OutboundChannelRegistrar $registrar,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_outbound_registry_list', methods: ['GET'])]
	#[IsGranted('ROLE_EDITOR')]
	public function list(Request $request): JsonResponse
	{
		$site = SiteRegistry::getCurrent();
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_EDITOR', 'ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		$siteId = (int) ($site->getId() ?? 0);
		$regTable = $this->tableNames->resolve('outbound_channel_registrations');
		$assignTable = $this->tableNames->resolve('outbound_channel_assignments');

		$where = ['(site_id = :siteId OR site_id = 0)'];
		$params = ['siteId' => $siteId];
		if ('' !== ($type = $request->query->getString('channelType'))) {
			$where[] = 'channel_type = :type';
			$params['type'] = $type;
		}
		if ('' !== ($plugin = $request->query->getString('pluginSlug'))) {
			$where[] = 'plugin_slug = :plugin';
			$params['plugin'] = $plugin;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT * FROM %s WHERE %s ORDER BY channel_type ASC, name ASC', $regTable, implode(' AND ', $where)),
			$params,
		);

		foreach ($rows as &$row) {
			$row['assignments'] = $this->connection->fetchAllAssociative(
				sprintf('SELECT assigned_to_type, assigned_to_id, assigned_to_label, assigned_to_url, enabled, has_overrides FROM %s WHERE registration_id = :regId ORDER BY assigned_to_label ASC', $assignTable),
				['regId' => (int) $row['id']],
			);
		}
		unset($row);

		return $this->json(['channels' => $rows]);
	}

	#[Route('/sync', name: 'api_admin_outbound_registry_sync', methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function sync(): JsonResponse
	{
		$site = SiteRegistry::getCurrent();
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		$siteId = (int) ($site->getId() ?? 0);
		$count = $this->registrar->syncAllProviders($siteId > 0 ? $siteId : null);
		$this->auditRecorder?->record(
			sprintf('Synchronized %d outbound channel registration(s)', $count),
			'outbound_registry_synced',
			'outbound_registry',
			details: ['synchronized' => $count],
			siteId: $siteId > 0 ? $siteId : null,
		);

		return $this->json(['synchronized' => $count]);
	}
}
