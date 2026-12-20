<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\EntityReferenceRepository;
use iikiti\CMS\Repository\Object\TemplateRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\Template\TemplateLayoutCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Complementary admin endpoints for Templates & Layouts CRUD:
 * layout/rule catalog metadata, template cloning, and conflict-checked deletion.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
class TemplateAdminController extends AppController
{
	#[Route('/api/admin/templates/meta', name: 'api_admin_templates_meta', methods: ['GET'])]
	public function meta(TemplateLayoutCatalog $catalog): JsonResponse
	{
		return $this->json([
			'layouts' => $catalog->layouts(),
			'rules' => $catalog->rules(),
		]);
	}

	#[Route('/api/admin/templates/{id}/clone', name: 'api_admin_templates_clone', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function cloneTemplate(
		int $id,
		TemplateRepository $templates,
		EntityManagerInterface $entityManager,
		?AuditRecorder $auditRecorder = null,
	): JsonResponse {
		$source = $this->loadReadable($templates, $id);
		if (!$source instanceof Template) {
			return $this->json(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->getUser();
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;

		$copy = new Template();
		$copy->setProperties(new ArrayCollection());
		$copy->setSiteId($siteId);
		$copy->setCreatorId($user instanceof User ? (int) ($user->getId() ?? 0) : 0);
		$copy->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$sourceTitle = $source->getTitle();
		$copy->setProperty('title', (null !== $sourceTitle && '' !== $sourceTitle ? $sourceTitle : 'Template').' (Copy)');
		$sourceLayout = $source->getLayout();
		$copy->setLayout('' !== $sourceLayout ? $sourceLayout : Template::DEFAULT_LAYOUT);
		$copy->setRegions($source->getRegions());
		$copy->setAssignments($source->getAssignments());
		$blocks = $source->getBlocks() ?? $source->getBlocksDraft() ?? [];
		$copy->setProperty('blocks', $blocks);
		$copy->setProperty('blocks_draft', $blocks);
		$settings = $source->getSettings();
		if ([] !== $settings) {
			$copy->setProperty('settings', $settings);
		}

		$entityManager->persist($copy);
		$entityManager->flush();

		$auditRecorder?->record(
			summary: sprintf('Cloned template #%d to #%d', $id, (int) $copy->getId()),
			action: 'created',
			objectType: 'Template',
			objectId: (int) $copy->getId(),
		);

		return $this->json([
			'id' => (int) $copy->getId(),
			'title' => $copy->getTitle(),
			'layout' => $copy->getLayout(),
			'regions' => $copy->getRegions(),
			'assignments' => $copy->getAssignments(),
		], Response::HTTP_CREATED);
	}

	#[Route('/api/admin/templates/{id}', name: 'api_admin_templates_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function deleteTemplate(
		int $id,
		Request $request,
		TemplateRepository $templates,
		EntityManagerInterface $entityManager,
		SiteAccessPolicy $siteAccessPolicy,
		\iikiti\CMS\Doctrine\DatabaseTableNameResolver $tableNames,
		?AuditRecorder $auditRecorder = null,
		?DatabaseCacheManager $cacheManager = null,
		?ImpactGuardService $impactGuard = null,
		?EntityReferenceRepository $entityReferences = null,
	): JsonResponse {
		$template = $this->loadReadable($templates, $id);
		if (!$template instanceof Template) {
			return $this->json(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$templateSiteId = (int) $template->getSiteId();
		if (0 === $templateSiteId && !$siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Only global administrators can delete global templates.'], Response::HTTP_FORBIDDEN);
		}

		$conn = $entityManager->getConnection();
		$propsTable = $tableNames->resolve('object_properties');
		$objectsTable = $tableNames->resolve('objects');
		$scopeSql = $templateSiteId > 0 ? ' AND o.site_id = :siteId' : '';
		$params = ['tplId' => (string) $id];
		if ($templateSiteId > 0) {
			$params['siteId'] = $templateSiteId;
		}
		$force = $request->query->getBoolean('force');

		if (null !== $impactGuard) {
			try {
				$impactGuard->assertCanProceed(
					'template',
					(string) $id,
					'delete',
					$templateSiteId,
					$force,
					$user,
					crossSiteAdmin: 0 === $templateSiteId && $siteAccessPolicy->isGlobalAdmin($user),
				);
			} catch (EntityImpactConflictException $e) {
				return $this->json($e->toResponsePayload(), Response::HTTP_CONFLICT);
			}
		}

		$conflictCount = $conn->transactional(static function () use ($conn, $entityManager, $template, $force, $propsTable, $objectsTable, $scopeSql, $params, $entityReferences, $id, $templateSiteId): int {
			if (!$force) {
				$refCount = (int) $conn->fetchOne(
					sprintf(
						"SELECT COUNT(*) FROM %s p INNER JOIN %s o ON o.id = p.object_id WHERE p.name = 'template_id' AND TRIM(BOTH '\"' FROM p.value::text) = :tplId%s",
						$propsTable,
						$objectsTable,
						$scopeSql,
					),
					$params,
				);
				if ($refCount > 0) {
					return $refCount;
				}
			}

			if ($force) {
				$conn->executeStatement(
					sprintf(
						"DELETE FROM %s p USING %s o WHERE o.id = p.object_id AND p.name = 'template_id' AND TRIM(BOTH '\"' FROM p.value::text) = :tplId%s",
						$propsTable,
						$objectsTable,
						$scopeSql,
					),
					$params,
				);
				$entityReferences?->deleteForTargetRelation('template', (string) $id, 'template', $templateSiteId > 0 ? $templateSiteId : null);
			}

			$entityManager->remove($template);
			$entityManager->flush();

			return 0;
		});

		if ($conflictCount > 0) {
			return $this->json([
				'error' => sprintf('Template is explicitly assigned to %d page(s). Pass ?force=1 to detach and delete.', $conflictCount),
				'referencingCount' => $conflictCount,
			], Response::HTTP_CONFLICT);
		}

		$cacheManager?->bumpGeneration(\iikiti\CMS\Entity\ObjectProperty::class);
		$cacheManager?->bumpGeneration(\iikiti\CMS\Entity\Object\Page::class);

		$auditRecorder?->record(
			summary: sprintf('Deleted template #%d (%s)', $id, $template->getTitle() ?? ''),
			action: 'deleted',
			objectType: 'Template',
			objectId: $id,
		);

		return $this->json(['ok' => true, 'deleted' => $id]);
	}

	private function loadReadable(TemplateRepository $templates, int $id): ?Template
	{
		$template = $templates->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$template instanceof Template) {
			return null;
		}
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$tSiteId = (int) $template->getSiteId();
		if (0 !== $tSiteId && $tSiteId !== $currentSiteId) {
			return null;
		}

		return $template;
	}
}
