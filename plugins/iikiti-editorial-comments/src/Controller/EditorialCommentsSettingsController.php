<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;
use iikiti\Extension\EditorialComments\Security\EditorialCommentAccessPolicy;
use iikiti\Extension\EditorialComments\Service\EditorialCommentsSettings;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EditorialCommentsBundle::PLUGIN_SLUG)]
#[Route('/api/admin/plugins/iikiti-editorial-comments/settings', name: 'api_admin_editorial_comments_settings_')]
final class EditorialCommentsSettingsController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly EntityManagerInterface $entityManager,
		private readonly EditorialCommentAccessPolicy $accessPolicy,
		private readonly EditorialCommentsSettings $settings,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'get', methods: ['GET'])]
	public function show(): JsonResponse
	{
		$user = $this->getUser();
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$user instanceof User || !$site instanceof Site || null === $site->getId()) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}
		try {
			$this->accessPolicy->assertPluginActive($site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		}
		if (!$this->accessPolicy->canManageSettings($user, $site)) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$cfg = $this->settings->forSite($site);

		return $this->json([
			'unresolvedPublishPolicy' => $cfg['unresolved_publish_policy'],
			'notifyMentionsEmail' => $cfg['notify_mentions_email'],
			'syncReviewTasks' => $cfg['sync_review_tasks'],
			'autoResolveOnPublish' => $cfg['auto_resolve_on_publish'],
		]);
	}

	#[Route('', name: 'put', methods: ['PUT'])]
	public function update(Request $request): JsonResponse
	{
		$user = $this->getUser();
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$user instanceof User || !$site instanceof Site || null === $site->getId()) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}
		try {
			$this->accessPolicy->assertPluginActive($site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		}
		if (!$this->accessPolicy->canManageSettings($user, $site)) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$decoded = json_decode($request->getContent(), true);
		$input = is_array($decoded) ? $decoded : [];
		try {
			$normalized = $this->settings->normalizeForSave($input, $site);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$config = $site->getConfiguration();
		$config->setPluginConfiguration(EditorialCommentsBundle::PLUGIN_SLUG, $normalized);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: 'Updated editorial comments plugin settings.',
			action: 'updated',
			objectType: 'Site',
			objectId: (int) $site->getId(),
			details: $normalized,
			siteId: (int) $site->getId(),
		);

		return $this->json($normalized);
	}
}
