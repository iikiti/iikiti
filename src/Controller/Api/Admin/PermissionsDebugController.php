<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\Debug\AccessDecisionExplainer;
use iikiti\CMS\Security\Debug\ExplainAccessRequest;
use iikiti\CMS\Security\Debug\PermissionMatrixBuilder;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_ADMIN')]
#[Route('/api/admin/security/permissions')]
final readonly class PermissionsDebugController
{
	/** @var array<string, string> */
	private const array SEARCHABLE_DB_TYPES = [
		'page' => 'page',
		'template' => 'template',
		'reusableblock' => 'reusableblock',
		'reusable_block' => 'reusableblock',
		'customcontententry' => 'customcontententry',
		'custom_content_entry' => 'customcontententry',
		'digitalassetfolder' => 'digitalassetfolder',
		'digital_asset_folder' => 'digitalassetfolder',
	];

	public function __construct(
		private PermissionMatrixBuilder $matrixBuilder,
		private AccessDecisionExplainer $explainer,
		private UserRepository $userRepository,
		private SiteRepository $siteRepository,
		private SiteAccessPolicy $siteAccessPolicy,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private Security $security,
	) {
	}

	#[Route('/matrix', name: 'api_admin_permissions_matrix', methods: ['GET'])]
	public function matrix(Request $request): JsonResponse
	{
		$viewer = $this->requireUser();
		$siteIdRaw = $request->query->get('siteId');
		$requestedSiteId = null !== $siteIdRaw && '' !== $siteIdRaw ? (int) $siteIdRaw : null;

		try {
			// Authorize site scope BEFORE resolving userId to avoid user-existence oracles.
			$authorizedSiteId = $this->matrixBuilder->resolveAuthorizedSiteId($viewer, $requestedSiteId);
		} catch (AccessDeniedException $e) {
			throw new AccessDeniedHttpException($e->getMessage(), $e);
		}

		$highlightUser = null;
		$userIdRaw = $request->query->get('userId');
		if (null !== $userIdRaw && '' !== $userIdRaw && ctype_digit($userIdRaw)) {
			$loaded = $this->userRepository->find((int) $userIdRaw);
			if (!$loaded instanceof User) {
				if (!$this->siteAccessPolicy->isGlobalAdmin($viewer)) {
					throw new AccessDeniedHttpException('User is unavailable in your authorized site scope.');
				}
				throw new NotFoundHttpException(sprintf('User #%d not found.', (int) $userIdRaw));
			}
			$highlightUser = $loaded;
		}

		$search = $request->query->get('search');
		$objectType = $request->query->get('objectType');

		try {
			$payload = $this->matrixBuilder->build(
				viewer: $viewer,
				siteId: $authorizedSiteId,
				highlightUser: $highlightUser,
				search: \is_string($search) ? $search : null,
				objectTypeFilter: \is_string($objectType) ? $objectType : null,
			);
		} catch (AccessDeniedException $e) {
			throw new AccessDeniedHttpException($e->getMessage(), $e);
		}

		return new JsonResponse($payload, Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
	}

	#[Route('/explain', name: 'api_admin_permissions_explain', methods: ['POST'])]
	public function explain(Request $request): JsonResponse
	{
		$viewer = $this->requireUser();
		$decoded = json_decode($request->getContent(), true);
		if (!\is_array($decoded)) {
			throw new BadRequestHttpException('Invalid JSON request body.');
		}

		try {
			$dto = ExplainAccessRequest::fromArray($decoded);
			$payload = $this->explainer->explain($viewer, $dto);
		} catch (AccessDeniedException $e) {
			throw new AccessDeniedHttpException($e->getMessage(), $e);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		}

		return new JsonResponse($payload, Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
	}

	#[Route('/objects', name: 'api_admin_permissions_objects', methods: ['GET'])]
	public function objects(Request $request): JsonResponse
	{
		$viewer = $this->requireUser();
		$objectType = strtolower(trim($request->query->getString('objectType', 'page')));
		$siteId = max(0, $request->query->getInt('siteId', 0));
		$search = strtolower(trim($request->query->getString('search', '')));

		$isGlobalAdmin = $this->siteAccessPolicy->isGlobalAdmin($viewer);
		if ($siteId > 0) {
			$site = $this->siteRepository->find($siteId, null, null, ['filterBySite' => false]);
			if (!$site instanceof Site) {
				throw new AccessDeniedHttpException('Site is inaccessible.');
			}
			if (!$isGlobalAdmin && !$this->siteAccessPolicy->canManageSite($viewer, $site, ['ROLE_ADMIN', 'ROLE_SYSTEM'])) {
				throw new AccessDeniedHttpException('You do not have permission to list objects for this site.');
			}
		} elseif (!$isGlobalAdmin) {
			throw new AccessDeniedHttpException('Global administrator privileges are required to list global objects.');
		}

		$dbType = self::SEARCHABLE_DB_TYPES[$objectType] ?? null;
		if (null === $dbType) {
			return new JsonResponse(['items' => []], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
		}

		$objectLookup = $this->tableNames->resolve('object_lookup');
		$objectProperties = $this->tableNames->resolve('object_properties');
		$params = ['dbType' => $dbType];
		$where = ['LOWER(o.type) = :dbType'];

		if ('digitalassetfolder' === $dbType) {
			if (!$isGlobalAdmin) {
				$folderSites = $this->tableNames->resolve('digital_asset_folder_site_grants');
				$where[] = sprintf(
					'(NOT EXISTS (SELECT 1 FROM %1$s fs_any WHERE fs_any.folder_id = o.id) OR EXISTS (SELECT 1 FROM %1$s fs WHERE fs.folder_id = o.id AND fs.site_id = :siteId))',
					$folderSites,
				);
				$params['siteId'] = $siteId;
			}
		} elseif ($siteId > 0) {
			$where[] = 'o.site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		$searchJoin = '';
		if ('' !== $search) {
			$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
			$where[] = "(LOWER(COALESCE(pt.value #>> '{}', pn.value #>> '{}', '')) LIKE :search OR CAST(o.id AS text) LIKE :search)";
			$params['search'] = '%'.$escaped.'%';
		}

		$sql = sprintf(
			"SELECT o.id, o.site_id,
				COALESCE(pt.value #>> '{}', pn.value #>> '{}', '') AS label
			FROM %s o
			LEFT JOIN %s pt ON pt.object_id = o.id AND pt.name = 'title'
			LEFT JOIN %s pn ON pn.object_id = o.id AND pn.name = 'name'
			%s
			WHERE %s
			ORDER BY o.id DESC
			LIMIT 25",
			$objectLookup,
			$objectProperties,
			$objectProperties,
			$searchJoin,
			implode(' AND ', $where),
		);

		/** @var list<array{id: int|string, site_id: int|string, label: string}> $rows */
		$rows = $this->connection->fetchAllAssociative($sql, $params);
		$items = [];
		foreach ($rows as $row) {
			$id = (int) $row['id'];
			$label = '' !== trim($row['label']) ? $row['label'] : sprintf('#%d', $id);
			$items[] = [
				'id' => $id,
				'siteId' => (int) $row['site_id'],
				'label' => $label,
				'objectType' => $objectType,
			];
		}

		return new JsonResponse(['items' => $items], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
	}

	private function requireUser(): User
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authenticated user required.');
		}

		return $user;
	}
}
