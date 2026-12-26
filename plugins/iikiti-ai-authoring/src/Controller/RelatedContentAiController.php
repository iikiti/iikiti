<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Controller;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\IntranetPrincipalResolver;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\AiAuthoring\RelatedContent\ComplementSuggestionGenerator;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/related-content')]
#[IsGranted('ROLE_ADMIN')]
#[RequiresPlugin(AiAuthoringConfig::PLUGIN_SLUG)]
final class RelatedContentAiController extends AbstractController
{
	public function __construct(
		private readonly ComplementSuggestionGenerator $generator,
		private readonly PluginActivationChecker $activationChecker,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly IntranetPrincipalResolver $principalResolver,
		private readonly MfaAuthenticationGate $mfaGate,
		#[Autowire(service: 'limiter.related_content_ai')]
		private readonly RateLimiterFactoryInterface $rateLimiter,
	) {
	}

	#[Route('/objects/{id}/suggestions/ai', name: 'api_admin_related_content_suggestions_ai', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function suggest(int $id): JsonResponse
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site || null === $site->getId()) {
			return $this->privateJson(['error' => 'site_not_found'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->activationChecker->isActiveForSite('iikiti-related-content', $site)) {
			return $this->privateJson(['error' => 'plugin_inactive'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->privateJson(['error' => 'mfa_required'], Response::HTTP_FORBIDDEN);
		}
		$actor = $this->principalResolver->resolveAuthenticatedUser();
		if (!$actor instanceof User || !$this->siteAccessPolicy->canManageSite($actor, $site)) {
			return $this->privateJson(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
		}

		$limiter = $this->rateLimiter->create('user_'.$actor->getId());
		if (!$limiter->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		try {
			$result = $this->generator->generate($site, $id, $actor);

			return $this->privateJson($result, Response::HTTP_CREATED);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => 'not_found', 'message' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\LogicException $e) {
			return $this->privateJson(['error' => 'feature_unavailable', 'message' => $e->getMessage()], Response::HTTP_CONFLICT);
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
	}
}
