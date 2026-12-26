<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Controller\Api;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\ServiceWorker\ServiceWorkerComposer;
use iikiti\CMS\ServiceWorker\ServiceWorkerCompositionResult;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\Extension\Pwa\Manifest\WebManifestBuilder;
use iikiti\Extension\Pwa\Pipeline\PwaPipelineTriggerProvider;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/plugins/iikiti-pwa')]
#[IsGranted('ROLE_SITE_MANAGER')]
final class PwaAdminController extends AbstractController
{
	public function __construct(
		private readonly PluginActivationChecker $activationChecker,
		private readonly SettingsManager $settingsManager,
		private readonly WebManifestBuilder $manifestBuilder,
		private readonly ServiceWorkerComposer $serviceWorkerComposer,
		private readonly AsyncPipelineDispatcher $pipelineDispatcher,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly ?ObjectRepository $objectRepository = null,
		private readonly ?SectionAccessEvaluator $sectionAccessEvaluator = null,
	) {
	}

	#[Route('/status', name: 'pwa_admin_status', methods: ['GET'])]
	public function status(Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite(requireActive: false);
		if ($site instanceof JsonResponse) {
			return $site;
		}

		$siteId = (int) $site->getId();
		$active = $this->activationChecker->isActiveForSite(PwaSettingsSchemaProvider::PLUGIN_SLUG, $site);
		$settings = $this->settingsManager->read(SettingsScope::Site, $siteId, PwaSettingsSchemaProvider::NAMESPACE);
		$values = is_array($settings['values'] ?? null) ? $settings['values'] : [];
		$manifest = $this->manifestBuilder->build($site, $values);
		$swResult = $this->serviceWorkerComposer->compose($site);
		$intranet = IntranetSiteConfig::fromSite($site)->isIntranetMode();
		$icons = is_array($manifest['icons'] ?? null) ? $manifest['icons'] : [];
		$enabled = (bool) ($values['enabled'] ?? false);
		$offlineEnabled = (bool) ($values['offlineEnabled'] ?? false);

		return $this->privateJson([
			'siteId' => $siteId,
			'pluginActive' => $active,
			'enabled' => $enabled,
			'offlineEnabled' => $offlineEnabled,
			'preset' => (string) ($values['preset'] ?? 'static_site'),
			'cacheVersion' => max(1, (int) ($values['cacheVersion'] ?? 1)),
			'checks' => [
				'https' => $request->isSecure(),
				'intranetBlocked' => $intranet,
				'manifestConfigured' => '' !== trim((string) ($values['name'] ?? '')),
				'iconsValid' => [] !== $icons,
				'iconCount' => count($icons),
				'serviceWorkerState' => $swResult->state,
				'serviceWorkerActive' => ServiceWorkerCompositionResult::STATE_ACTIVE === $swResult->state,
				'offlinePageReachable' => $this->isOfflinePageReachable($site, $active, $enabled, $offlineEnabled, $intranet, $values),
			],
		]);
	}

	#[Route('/cache/bump', name: 'pwa_admin_cache_bump', methods: ['POST'])]
	public function bumpCacheVersion(): JsonResponse
	{
		$site = $this->resolveAuthorizedSite(requireActive: true);
		if ($site instanceof JsonResponse) {
			return $site;
		}

		$siteId = (int) $site->getId();
		$settings = $this->settingsManager->read(SettingsScope::Site, $siteId, PwaSettingsSchemaProvider::NAMESPACE);
		$values = is_array($settings['values'] ?? null) ? $settings['values'] : [];
		$previousVersion = max(1, (int) ($values['cacheVersion'] ?? 1));
		$nextVersion = $previousVersion + 1;

		$user = $this->getUser();
		$saveResult = $this->settingsManager->save(
			scope: SettingsScope::Site,
			targetId: $siteId,
			namespace: PwaSettingsSchemaProvider::NAMESPACE,
			incoming: ['cacheVersion' => $nextVersion],
			actor: $user instanceof User ? $user : null,
			note: 'pwa_cache_version_bump',
			requirePrecondition: false,
		);

		if (!$saveResult['ok']) {
			$details = $saveResult['body']['details'] ?? [$saveResult['body']['error'] ?? 'Validation failed.'];

			return $this->privateJson([
				'error' => 'validation_failed',
				'errors' => $details,
			], $saveResult['status'] >= 400 ? $saveResult['status'] : Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$this->pipelineDispatcher->dispatch(
			siteId: $siteId,
			triggerKey: PwaPipelineTriggerProvider::TRIGGER_CACHE_VERSION_BUMPED,
			triggerPayload: [
				'site_id' => $siteId,
				'cache_version' => $nextVersion,
				'previous_version' => $previousVersion,
			],
		);

		return $this->privateJson([
			'siteId' => $siteId,
			'previousVersion' => $previousVersion,
			'cacheVersion' => $nextVersion,
		]);
	}

	private function resolveAuthorizedSite(bool $requireActive): Site|JsonResponse
	{
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			return $this->privateJson(['error' => 'A valid site context is required.'], Response::HTTP_BAD_REQUEST);
		}

		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			return $this->privateJson(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		if ($requireActive && !$this->activationChecker->isActiveForSite(PwaSettingsSchemaProvider::PLUGIN_SLUG, $site)) {
			return $this->privateJson(['error' => 'iikiti-pwa plugin is not active for this site.'], Response::HTTP_NOT_FOUND);
		}

		return $site;
	}

	/** @param array<string, mixed> $values */
	private function isOfflinePageReachable(
		Site $site,
		bool $active,
		bool $enabled,
		bool $offlineEnabled,
		bool $intranet,
		array $values,
	): bool {
		if (!$active || !$enabled || !$offlineEnabled || $intranet) {
			return false;
		}

		if ('page' !== ($values['fallbackMode'] ?? 'builtin')) {
			return true;
		}

		$pageId = trim((string) ($values['fallbackPageId'] ?? ''));
		if ('' === $pageId || !ctype_digit($pageId) || null === $this->objectRepository) {
			return false;
		}

		$page = $this->objectRepository->find((int) $pageId);
		if (!$page instanceof DbObject || (int) $page->getSiteId() !== (int) $site->getId() || !$page->isPublished()) {
			return false;
		}

		if (null !== $this->sectionAccessEvaluator && !$this->sectionAccessEvaluator->isPubliclyAccessible($page, $site)) {
			return false;
		}

		return true;
	}

	/** @param array<string, mixed> $data */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
	}
}
