<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\GeoRouting\Audit\GeoRoutingAuditActionProvider;
use iikiti\Extension\GeoRouting\Entity\GeoRoutingRule;
use iikiti\Extension\GeoRouting\GeoRoutingBundle;
use iikiti\Extension\GeoRouting\Repository\GeoRoutingRuleRepository;
use iikiti\Extension\GeoRouting\Resolver\CompositeGeoResolver;
use iikiti\Extension\GeoRouting\Resolver\GeoAppSettings;
use iikiti\Extension\GeoRouting\Resolver\MaxMindMmdbGeoProvider;
use iikiti\Extension\GeoRouting\Service\GeoRuleCache;
use iikiti\Extension\GeoRouting\Service\GeoRuleMatcher;
use iikiti\Extension\GeoRouting\Service\GeoRuleValidator;
use iikiti\Extension\GeoRouting\Service\GeoSiteSettings;
use iikiti\Extension\GeoRouting\Service\GeoSuggestionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(GeoRoutingBundle::PLUGIN_SLUG)]
final class GeoRoutingAdminController extends AbstractController
{
	private const int MAX_MAP_ENTRIES = 256;
	private const int MAX_BANNER_MESSAGE_LENGTH = 500;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly GeoRoutingRuleRepository $ruleRepository,
		private readonly GeoRuleValidator $validator,
		private readonly GeoRuleMatcher $matcher,
		private readonly GeoRuleCache $ruleCache,
		private readonly GeoAppSettings $appSettings,
		private readonly GeoSiteSettings $siteSettings,
		private readonly MaxMindMmdbGeoProvider $mmdbProvider,
		private readonly CompositeGeoResolver $geoResolver,
		private readonly GeoSuggestionService $suggestionService,
		private readonly AuditRecorder $auditRecorder,
		private readonly ApplicationRegistry $applications,
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[Route('/api/admin/geo-routing/settings', name: 'admin_geo_routing_settings_get', methods: ['GET'])]
	#[IsGranted('ROLE_ADMIN')]
	public function getAppSettings(): JsonResponse
	{
		if (!$this->isCurrentUserGlobalAdmin()) {
			return $this->privateJson(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}

		return $this->privateJson([
			'settings' => $this->appSettings->toPublicArray(),
			'database' => $this->mmdbProvider->getDatabaseStatus(),
		]);
	}

	#[Route('/api/admin/geo-routing/settings', name: 'admin_geo_routing_settings_put', methods: ['PUT'])]
	#[IsGranted('ROLE_ADMIN')]
	public function updateAppSettings(Request $request): JsonResponse
	{
		if (!$this->isCurrentUserGlobalAdmin()) {
			return $this->privateJson(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		if (!$this->applications->hasCurrentApplication()) {
			return $this->privateJson(['error' => 'No active application found.'], Response::HTTP_NOT_FOUND);
		}
		$application = $this->applications->getCurrent();

		$mmdbPath = null;
		if (isset($payload['mmdbPath']) && is_string($payload['mmdbPath']) && '' !== trim($payload['mmdbPath'])) {
			$candidate = trim($payload['mmdbPath']);
			// HTTP-supplied MMDB paths must reside strictly inside var/geoip/.
			if (null === $this->mmdbProvider->validateMmdbPath($candidate, enforceBaseDir: true)) {
				return $this->privateJson(['error' => 'mmdbPath must be an existing, readable .mmdb file inside the configured GeoIP directory.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$mmdbPath = $candidate;
		}

		$providerOrder = is_string($payload['providerOrder'] ?? null) ? strtolower(trim($payload['providerOrder'])) : GeoAppSettings::ORDER_MMDB_FIRST;
		if (!in_array($providerOrder, GeoAppSettings::VALID_ORDERS, true)) {
			return $this->privateJson(['error' => 'Invalid providerOrder.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$headerPriority = [];
		if (isset($payload['headerPriority']) && is_array($payload['headerPriority'])) {
			foreach ($payload['headerPriority'] as $entry) {
				if (is_string($entry)) {
					$key = strtolower(trim($entry));
					if (in_array($key, GeoAppSettings::VALID_HEADER_PROVIDERS, true) && !in_array($key, $headerPriority, true)) {
						$headerPriority[] = $key;
					}
				}
			}
		}

		$config = $application->getConfiguration();
		$config->set('geo_routing', [
			'mmdbPath' => $mmdbPath,
			'providerOrder' => $providerOrder,
			'headerPriority' => $headerPriority,
		]);
		$application->setConfiguration($config);
		$this->entityManager->flush();
		$this->appSettings->reset();
		$this->mmdbProvider->reset();

		$this->auditRecorder->record(
			summary: 'Updated application GeoIP resolver settings.',
			action: GeoRoutingAuditActionProvider::ACTION_APP_SETTINGS_UPDATED,
			objectType: 'application',
			objectId: $application->getId(),
			siteId: 0,
		);

		return $this->privateJson([
			'settings' => $this->appSettings->toPublicArray(),
			'database' => $this->mmdbProvider->getDatabaseStatus(),
		]);
	}

	#[Route('/api/site/{siteId}/geo-routing/settings', name: 'site_geo_routing_settings_get', requirements: ['siteId' => '\d+'], methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function getSiteSettings(int $siteId): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		if ($site instanceof JsonResponse) {
			return $site;
		}

		return $this->privateJson([
			'siteId' => $siteId,
			'settings' => $this->siteSettings->forSite($site),
		]);
	}

	#[Route('/api/site/{siteId}/geo-routing/settings', name: 'site_geo_routing_settings_put', requirements: ['siteId' => '\d+'], methods: ['PUT'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function updateSiteSettings(int $siteId, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		if ($site instanceof JsonResponse) {
			return $site;
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$bannerMessage = is_string($payload['bannerMessage'] ?? null) ? trim($payload['bannerMessage']) : '';
		if (strlen($bannerMessage) > self::MAX_BANNER_MESSAGE_LENGTH) {
			return $this->privateJson(['error' => 'bannerMessage must be at most 500 characters.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$config = $site->getConfiguration();
		$config->set('geo_routing', [
			'serverRoutingEnabled' => (bool) ($payload['serverRoutingEnabled'] ?? false),
			'bannerEnabled' => (bool) ($payload['bannerEnabled'] ?? false),
			'bannerMessage' => $bannerMessage,
			'countryLocaleMap' => $this->sanitizeMap($payload['countryLocaleMap'] ?? [], '/^[A-Z]{2}$/D', '/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8}){0,3}$/D', false),
			'countryCurrencyMap' => $this->sanitizeMap($payload['countryCurrencyMap'] ?? [], '/^[A-Z]{2}$/D', '/^[A-Z]{3}$/D', true),
			'excludedPaths' => $this->sanitizePathList($payload['excludedPaths'] ?? []),
		]);
		$site->setConfiguration($config);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated GeoIP routing settings for site #%d.', $siteId),
			action: GeoRoutingAuditActionProvider::ACTION_SETTINGS_UPDATED,
			objectType: 'site',
			objectId: $siteId,
			siteId: $siteId,
		);

		return $this->privateJson([
			'siteId' => $siteId,
			'settings' => $this->siteSettings->forSite($site),
		]);
	}

	#[Route('/api/site/{siteId}/geo-routing/rules', name: 'site_geo_routing_rules_list', requirements: ['siteId' => '\d+'], methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listRules(int $siteId): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		if ($site instanceof JsonResponse) {
			return $site;
		}

		$rules = $this->ruleRepository->findAllForSite($siteId);

		return $this->privateJson([
			'items' => array_map(static fn (GeoRoutingRule $r): array => $r->toArray(), $rules),
		]);
	}

	#[Route('/api/site/{siteId}/geo-routing/rules', name: 'site_geo_routing_rules_create', requirements: ['siteId' => '\d+'], methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function createRule(int $siteId, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		if ($site instanceof JsonResponse) {
			return $site;
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$data = $this->validator->validateAndNormalize($payload);
		} catch (\InvalidArgumentException $exception) {
			return $this->privateJson(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$rule = new GeoRoutingRule($siteId, $data['name']);
		$this->applyRuleData($rule, $data);

		$this->entityManager->persist($rule);
		$this->entityManager->flush();
		$this->ruleCache->invalidateSite($siteId);

		$this->auditRecorder->record(
			summary: sprintf('Created geo-routing rule "%s" (#%d).', $rule->getName(), (int) $rule->getId()),
			action: GeoRoutingAuditActionProvider::ACTION_RULE_CREATED,
			objectType: 'geo_routing_rule',
			objectId: $rule->getId(),
			siteId: $siteId,
		);

		return $this->privateJson($rule->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/api/site/{siteId}/geo-routing/rules/{id}', name: 'site_geo_routing_rules_update', requirements: ['siteId' => '\d+', 'id' => '\d+'], methods: ['PUT'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function updateRule(int $siteId, int $id, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		if ($site instanceof JsonResponse) {
			return $site;
		}

		$rule = $this->ruleRepository->findOneForSite($siteId, $id);
		if (null === $rule) {
			return $this->privateJson(['error' => 'Rule not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$data = $this->validator->validateAndNormalize($payload);
		} catch (\InvalidArgumentException $exception) {
			return $this->privateJson(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$this->applyRuleData($rule, $data);
		$this->entityManager->flush();
		$this->ruleCache->invalidateSite($siteId);

		$this->auditRecorder->record(
			summary: sprintf('Updated geo-routing rule "%s" (#%d).', $rule->getName(), (int) $rule->getId()),
			action: GeoRoutingAuditActionProvider::ACTION_RULE_UPDATED,
			objectType: 'geo_routing_rule',
			objectId: $rule->getId(),
			siteId: $siteId,
		);

		return $this->privateJson($rule->toArray());
	}

	#[Route('/api/site/{siteId}/geo-routing/rules/{id}', name: 'site_geo_routing_rules_delete', requirements: ['siteId' => '\d+', 'id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function deleteRule(int $siteId, int $id): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		if ($site instanceof JsonResponse) {
			return $site;
		}

		$rule = $this->ruleRepository->findOneForSite($siteId, $id);
		if (null === $rule) {
			return $this->privateJson(['error' => 'Rule not found.'], Response::HTTP_NOT_FOUND);
		}

		$ruleName = $rule->getName();
		$this->entityManager->remove($rule);
		$this->entityManager->flush();
		$this->ruleCache->invalidateSite($siteId);

		$this->auditRecorder->record(
			summary: sprintf('Deleted geo-routing rule "%s" (#%d).', $ruleName, $id),
			action: GeoRoutingAuditActionProvider::ACTION_RULE_DELETED,
			objectType: 'geo_routing_rule',
			objectId: $id,
			siteId: $siteId,
		);

		return new JsonResponse(null, Response::HTTP_NO_CONTENT, [
			'Cache-Control' => 'private, no-store',
		]);
	}

	#[Route('/api/site/{siteId}/geo-routing/test', name: 'site_geo_routing_test', requirements: ['siteId' => '\d+'], methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function testGeo(int $siteId, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		if ($site instanceof JsonResponse) {
			return $site;
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$ip = is_string($payload['ip'] ?? null) ? trim($payload['ip']) : '';
		$path = is_string($payload['path'] ?? null) && str_starts_with(trim($payload['path']), '/') ? trim($payload['path']) : '/';
		$simulatedHeaders = [];
		if (isset($payload['headers']) && is_array($payload['headers'])) {
			foreach ($payload['headers'] as $name => $val) {
				if (is_string($name) && is_string($val)) {
					$simulatedHeaders[strtolower(trim($name))] = trim($val);
				}
			}
		}

		$geo = $this->geoResolver->resolveWithHeaders(
			$ip,
			static fn (string $name): ?string => $simulatedHeaders[strtolower($name)] ?? null,
			[] !== $simulatedHeaders,
			bypassActivationCheck: true,
		);

		$compiled = $this->ruleCache->getCompiledForSite($siteId);
		$matchedRule = $this->matcher->match($compiled, $path, $geo);
		$synthetic = Request::create($path, 'GET');
		$suggestions = $this->suggestionService->suggest($site, $synthetic, $geo);

		return $this->privateJson([
			'geo' => $geo->toPublicArray(),
			'matchedRule' => $matchedRule,
			'suggestions' => $suggestions,
		]);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function applyRuleData(GeoRoutingRule $rule, array $data): void
	{
		$rule->
			setName((string) $data['name'])->
			setEnabled((bool) $data['enabled'])->
			setPriority((int) $data['priority'])->
			setMatchCountries($data['matchCountries'])->
			setMatchRegions($data['matchRegions'])->
			setMatchContinents($data['matchContinents'])->
			setMatchEu($data['matchEu'])->
			setNegateGeo((bool) $data['negateGeo'])->
			setPathPattern((string) $data['pathPattern'])->
			setPathMatchType((string) $data['pathMatchType'])->
			setActionType((string) $data['actionType'])->
			setTargetUrl($data['targetUrl'])->
			setStatusCode((int) $data['statusCode'])->
			setSuggestedLocale($data['suggestedLocale'])->
			setSuggestedCurrency($data['suggestedCurrency'])->
			setBannerMessage($data['bannerMessage'])->
			setPreserveQueryString((bool) $data['preserveQueryString']);
	}

	private function isCurrentUserGlobalAdmin(): bool
	{
		$user = $this->getUser();

		return $user instanceof User && $this->siteAccessPolicy->isGlobalAdmin($user);
	}

	private function resolveAuthorizedSite(int $siteId): Site|JsonResponse
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return $this->privateJson(['error' => 'Site not found or does not match current host.'], Response::HTTP_NOT_FOUND);
		}
		$site = SiteRegistry::getCurrent();
		if ($site->getId() !== $siteId) {
			return $this->privateJson(['error' => 'Site not found or does not match current host.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return $this->privateJson(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return $site;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function privateJson(array $payload, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($payload, $status, [
			'Cache-Control' => 'private, no-store',
		]);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function decodeJson(Request $request): ?array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * @return array<string, string>
	 */
	private function sanitizeMap(mixed $raw, string $keyPattern, string $valuePattern, bool $upperValue): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $k => $v) {
			if (count($out) >= self::MAX_MAP_ENTRIES) {
				break;
			}
			if (!is_string($k) || !is_string($v)) {
				continue;
			}
			$key = strtoupper(trim($k));
			$val = $upperValue ? strtoupper(trim($v)) : trim($v);
			if (1 === preg_match($keyPattern, $key) && 1 === preg_match($valuePattern, $val)) {
				$out[$key] = $val;
			}
		}

		return $out;
	}

	/**
	 * @return list<string>
	 */
	private function sanitizePathList(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $entry) {
			if (count($out) >= self::MAX_MAP_ENTRIES) {
				break;
			}
			if (is_string($entry) && str_starts_with(trim($entry), '/')) {
				$trimmed = trim($entry);
				if (strlen($trimmed) <= 512 && !in_array($trimmed, $out, true)) {
					$out[] = $trimmed;
				}
			}
		}

		return $out;
	}
}
