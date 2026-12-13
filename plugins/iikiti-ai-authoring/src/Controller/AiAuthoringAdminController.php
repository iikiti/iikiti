<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Controller;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\AiAuthoring\Provider\AiLayoutProviderRegistry;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfigResolver;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(AiAuthoringConfig::PLUGIN_SLUG)]
#[IsGranted('ROLE_SUPER_ADMIN')]
final class AiAuthoringAdminController extends AbstractController
{
	private const TEST_RATE_LIMIT_PER_MINUTE = 5;

	public function __construct(
		private readonly AiAuthoringConfigResolver $configResolver,
		private readonly AiLayoutProviderRegistry $providers,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly CacheItemPoolInterface $cache,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[Route('/api/admin/ai-authoring/config', name: 'api_admin_ai_authoring_config_get', methods: ['GET'])]
	public function getConfig(): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator privileges are required.'], Response::HTTP_FORBIDDEN);
		}
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->json(['error' => 'Multi-factor authentication is required.'], Response::HTTP_FORBIDDEN);
		}

		return $this->json($this->configResolver->resolve()->toRedactedArray(), Response::HTTP_OK);
	}

	#[Route('/api/admin/ai-authoring/config', name: 'api_admin_ai_authoring_config_put', methods: ['PUT'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function updateConfig(Request $request): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator privileges are required.'], Response::HTTP_FORBIDDEN);
		}
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->json(['error' => 'Multi-factor authentication is required.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$saved = $this->configResolver->save($payload);
			$this->auditRecorder?->record(
				'Updated AI authoring configuration',
				'updated_configuration',
				'Application',
				null,
				details: [
					'plugin' => AiAuthoringConfig::PLUGIN_SLUG,
					'provider' => $saved->provider,
					'model' => $saved->model,
					'enabled' => $saved->enabled,
				],
			);

			return $this->json($saved->toRedactedArray(), Response::HTTP_OK);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\RuntimeException) {
			return $this->json(['error' => 'Unable to save AI authoring configuration.'], Response::HTTP_INTERNAL_SERVER_ERROR);
		}
	}

	#[Route('/api/admin/ai-authoring/test-connection', name: 'api_admin_ai_authoring_test_connection', methods: ['POST'])]
	public function testConnection(): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator privileges are required.'], Response::HTTP_FORBIDDEN);
		}
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->json(['error' => 'Multi-factor authentication is required.'], Response::HTTP_FORBIDDEN);
		}

		$user = $this->getUser();
		$userId = $user instanceof User ? (int) ($user->getId() ?? 0) : 0;
		$rateKey = 'iikiti.ai_authoring.test_rate.'.$userId;
		$item = $this->cache->getItem($rateKey);
		$now = time();
		$timestamps = $item->isHit() && is_array($item->get()) ? $item->get() : [];
		$recent = array_values(array_filter($timestamps, static fn (mixed $ts): bool => is_int($ts) && ($now - $ts) < 60));
		if (count($recent) >= self::TEST_RATE_LIMIT_PER_MINUTE) {
			return $this->json(['ok' => false, 'error' => 'Too many connection test requests. Please wait a minute.'], Response::HTTP_TOO_MANY_REQUESTS);
		}
		$recent[] = $now;
		$item->set($recent);
		$item->expiresAfter(60);
		$this->cache->save($item);

		$config = $this->configResolver->resolve();
		try {
			$this->providers->get($config->provider)->testConnection($config);

			return $this->json([
				'ok' => true,
				'provider' => $config->provider,
				'model' => $config->model,
			], Response::HTTP_OK);
		} catch (\Throwable) {
			return $this->json([
				'ok' => false,
				'error' => 'Provider connection test failed. Verify endpoint, model, and API key.',
			], Response::HTTP_BAD_GATEWAY);
		}
	}
}
