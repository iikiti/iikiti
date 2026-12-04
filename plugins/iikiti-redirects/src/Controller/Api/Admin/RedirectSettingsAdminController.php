<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Redirects\Service\RedirectRuleCache;
use iikiti\Extension\Redirects\Service\RedirectSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(RedirectSettings::PLUGIN_SLUG)]
#[IsGranted('ROLE_SITE_MANAGER')]
final class RedirectSettingsAdminController extends AbstractController
{
	public function __construct(
		private readonly RedirectSettings $settings,
		private readonly RedirectRuleCache $cache,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $audit,
	) {
	}

	#[Route('/api/admin/plugins/iikiti-redirects/settings', name: 'api_admin_plugin_redirects_settings_get', methods: ['GET'])]
	public function get(): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		return $this->json($this->settings->forSite($site));
	}

	#[Route('/api/admin/plugins/iikiti-redirects/settings', name: 'api_admin_plugin_redirects_settings_update', methods: ['PUT'])]
	public function update(Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$normalized = $this->settings->normalize($payload);
		$site->getConfiguration()->setPluginConfiguration(RedirectSettings::PLUGIN_SLUG, $normalized);
		$this->entityManager->persist($site);
		$this->entityManager->flush();

		$siteId = (int) $site->getId();
		$this->cache->invalidateSite($siteId);
		$this->audit->record(
			action: 'redirect_settings_update',
			summary: sprintf('Updated redirect plugin settings for site #%d', $siteId),
			objectType: 'Site',
			objectId: $siteId,
			details: $normalized,
		);

		return $this->json($normalized);
	}

	private function resolveAuthorizedSite(): ?Site
	{
		$user = $this->getUser();
		if (!$user instanceof User || !SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return null;
		}
		$site = SiteRegistry::getCurrent();
		if (!$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER'])) {
			return null;
		}

		return $site;
	}
}
