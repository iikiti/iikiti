<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Controller\Api\Editor;

use iikiti\CMS\Content\Compliance\ContentTextSegment;
use iikiti\CMS\Content\Compliance\ToneConsistencyAnalyzerInterface;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\ContentHealth\Service\BrandLint\BrandComplianceLinterService;
use iikiti\Extension\ContentHealth\Service\BrandLint\PiiDetector;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(ContentHealthSettings::PLUGIN_SLUG)]
#[Route('/api/editor/content-health')]
final class BrandComplianceEditorController extends AbstractController
{
	public function __construct(
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly PluginActivationChecker $activationChecker,
		private readonly RevisionTargetRegistry $targets,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly ContentHealthSettings $settings,
		private readonly BrandComplianceLinterService $linter,
		private readonly PiiDetector $piiDetector,
		private readonly ?ToneConsistencyAnalyzerInterface $toneAnalyzer = null,
	) {
	}

	#[Route('/lint', name: 'api_editor_ch_brand_lint', methods: ['POST'])]
	public function lint(Request $request): JsonResponse
	{
		[$user, $site, $target, $error] = $this->resolveAuthorizedRequest($request);
		if (null !== $error || !$user instanceof User || !$site instanceof Site || !$target instanceof DbObject) {
			return $error ?? $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		$locale = is_array($payload) && is_string($payload['contentLocale'] ?? null) && '' !== trim($payload['contentLocale']) ?
			trim($payload['contentLocale']) :
			null;

		$report = $this->linter->lintObject($target, $site, $locale, draft: true);

		return $this->privateJson($report->toArray());
	}

	#[Route('/tone-check', name: 'api_editor_ch_tone_check', methods: ['POST'])]
	public function toneCheck(Request $request): JsonResponse
	{
		[$user, $site, $target, $error] = $this->resolveAuthorizedRequest($request);
		if (null !== $error || !$user instanceof User || !$site instanceof Site || !$target instanceof DbObject) {
			return $error ?? $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$siteSettings = $this->settings->forSite($site);
		if (!$siteSettings['brand_lint_ai_tone_enabled']) {
			return $this->json(['error' => 'AI tone consistency check is disabled for this site.'], Response::HTTP_SERVICE_UNAVAILABLE);
		}
		if (null === $this->toneAnalyzer || !$this->toneAnalyzer->isAvailable($site)) {
			return $this->json(['error' => 'AI tone consistency analysis is not available for this site.'], Response::HTTP_SERVICE_UNAVAILABLE);
		}

		$payload = json_decode($request->getContent(), true);
		$locale = is_array($payload) && is_string($payload['contentLocale'] ?? null) && '' !== trim($payload['contentLocale']) ?
			trim($payload['contentLocale']) :
			null;

		// Never trust client-redacted segments — extract from authoritative draft and redact server-side.
		$segments = $this->linter->extractSegments($target, $locale, draft: true);
		$redactedSegments = array_map(
			fn (ContentTextSegment $s): ContentTextSegment => new ContentTextSegment(
				text: $this->piiDetector->redact($s->text, redactEmails: true, redactPhones: true),
				blockId: $s->blockId,
				field: $s->field,
				regionId: $s->regionId,
			),
			$segments,
		);

		$styleGuideContext = $this->linter->buildStyleGuideContext($site, $locale);

		try {
			$result = $this->toneAnalyzer->analyze($site, $redactedSegments, $styleGuideContext, $user);

			return $this->privateJson($result);
		} catch (HttpExceptionInterface $e) {
			return $this->privateJson(['error' => $e->getMessage()], $e->getStatusCode());
		} catch (\LogicException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\Throwable) {
			return $this->privateJson(['error' => 'AI tone analysis provider request failed.'], Response::HTTP_BAD_GATEWAY);
		}
	}

	/**
	 * @return array{0: ?User, 1: ?Site, 2: ?DbObject, 3: ?JsonResponse}
	 */
	private function resolveAuthorizedRequest(Request $request): array
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return [null, null, null, $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED)];
		}
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return [null, null, null, $this->json(['error' => 'Multi-factor authentication is required.'], Response::HTTP_FORBIDDEN)];
		}

		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			return [null, null, null, $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST)];
		}
		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return [null, null, null, $this->json(['error' => 'Content Health plugin is not active for this site.'], Response::HTTP_NOT_FOUND)];
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return [null, null, null, $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST)];
		}

		$rawType = is_string($payload['contextType'] ?? null) ? strtolower(trim($payload['contextType'])) : 'object';
		$contextType = 'page' === $rawType ? 'object' : $rawType;
		$contextId = is_numeric($payload['contextId'] ?? null) ? (int) $payload['contextId'] : 0;
		if ($contextId <= 0) {
			return [null, null, null, $this->json(['error' => 'Valid contextId is required.'], Response::HTTP_BAD_REQUEST)];
		}

		$adapter = $this->targets->get($contextType);
		if (null === $adapter) {
			return [null, null, null, $this->json(['error' => 'Unsupported content type.'], Response::HTTP_BAD_REQUEST)];
		}

		$target = $adapter->load($contextId);
		if (!$target instanceof DbObject) {
			return [null, null, null, $this->json(['error' => 'Target object not found.'], Response::HTTP_NOT_FOUND)];
		}

		if (!$adapter->authorize($user, $target, 'write')) {
			return [null, null, null, $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN)];
		}

		$targetSiteId = (int) $target->getSiteId();
		$currentSiteId = (int) $site->getId();
		if (0 === $targetSiteId && !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return [null, null, null, $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN)];
		}
		if (0 !== $targetSiteId && $targetSiteId !== $currentSiteId) {
			return [null, null, null, $this->json(['error' => 'Cross-site access denied.'], Response::HTTP_FORBIDDEN)];
		}

		return [$user, $site, $target, null];
	}

	private function privateJson(mixed $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
