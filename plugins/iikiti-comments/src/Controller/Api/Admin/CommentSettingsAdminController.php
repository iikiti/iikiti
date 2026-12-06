<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Service\CommentSettings;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(CommentsBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_USER')]
#[Route('/api/admin/plugins/iikiti-comments')]
final class CommentSettingsAdminController extends AppController
{
	public function __construct(
		private readonly SiteRegistry $siteRegistry,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly CommentSettings $settings,
		private readonly ContentPublishingTypeRegistry $publishingTypes,
		private readonly ContentTypeDefinitionRepository $contentTypeDefinitions,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/settings', name: 'api_admin_comments_settings_get', methods: ['GET'])]
	public function getSettings(): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canConfigure($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		return $this->json([
			'settings' => $this->settings->getForSite($site),
			'availableObjectTypes' => $this->listAvailableObjectTypes((int) $site->getId()),
		]);
	}

	#[Route('/settings', name: 'api_admin_comments_settings_put', methods: ['PUT'])]
	public function updateSettings(Request $request): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canConfigure($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$before = $this->settings->getForSite($site);
		$after = $this->settings->saveForSite($site, $payload);

		$this->entityManager->persist($site);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: 'Updated iikiti-comments site settings',
			action: 'comment_settings_updated',
			objectType: 'site',
			objectId: $site->getId(),
			beforeState: $before,
			afterState: $after,
			siteId: (int) $site->getId(),
		);

		return $this->json([
			'ok' => true,
			'settings' => $after,
		]);
	}

	#[Route('/object-types', name: 'api_admin_comments_object_types', methods: ['GET'])]
	public function objectTypes(): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canConfigure($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		return $this->json([
			'items' => $this->listAvailableObjectTypes((int) $site->getId()),
		]);
	}

	private function canConfigure(Site $site): bool
	{
		$user = $this->getUser();

		return $user instanceof User && $this->siteAccessPolicy->canManageSite($user, $site, [
			'ROLE_SITE_MANAGER',
			'ROLE_ADMIN',
			'ROLE_SYSTEM',
		]);
	}

	/**
	 * @return list<array{type: string, label: string, category: string}>
	 */
	private function listAvailableObjectTypes(int $siteId): array
	{
		$types = [];
		$seen = [];

		foreach ($this->publishingTypes->all() as $def) {
			$key = strtolower($def->objectType);
			if ('comment' === $key || 'customcontententry' === $key || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$types[] = [
				'type' => $key,
				'label' => $def->label,
				'category' => 'core',
			];
		}

		foreach ($this->contentTypeDefinitions->findAvailableForSite($siteId) as $ct) {
			$key = strtolower($ct->getLogicalObjectType());
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$types[] = [
				'type' => $key,
				'label' => (string) ($ct->getProperties()->get('name')?->getValue() ?? $key),
				'category' => 'custom_content_type',
			];
		}

		return $types;
	}
}
