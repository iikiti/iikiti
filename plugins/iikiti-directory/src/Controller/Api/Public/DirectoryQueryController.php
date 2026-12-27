<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Controller\Api\Public;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\Extension\Directory\Entity\DirectoryDefinition;
use iikiti\Extension\Directory\Map\DirectoryMapProviderRegistry;
use iikiti\Extension\Directory\Repository\DirectoryDefinitionRepository;
use iikiti\Extension\Directory\Service\DirectoryQueryService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[RequiresPlugin('iikiti-directory')]
#[Route('/api/directory/public')]
final class DirectoryQueryController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly DirectoryDefinitionRepository $directories,
		private readonly DirectoryQueryService $queryService,
		private readonly PublishedContentContext $publishedContext,
		private readonly RequestCacheTagCollector $cacheTags,
		private readonly CacheTag $cacheTag,
		private readonly SectionAccessEvaluator $sectionAccess,
		private readonly DirectoryMapProviderRegistry $mapProviders,
		#[Autowire(service: 'limiter.forms_submit_ip')]
		private readonly RateLimiterFactory $ipLimiter,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/{directorySlug}/query', name: 'api_directory_public_query', methods: ['GET'], requirements: ['directorySlug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function query(string $directorySlug, Request $request): JsonResponse
	{
		if (!SiteRegistry::hasCurrent()) {
			return $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}

		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->ipLimiter->create('dir_q:'.$siteId.':'.$clientIp)->consume()->isAccepted()) {
			return $this->json(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$user = $this->getUser();
		$siteDecision = $this->sectionAccess->evaluateSiteDefault($user instanceof User ? $user : null, $site);
		$isRestricted = SectionAccessDecision::ALLOW !== $siteDecision || null !== $user;
		if (SectionAccessDecision::ALLOW !== $siteDecision) {
			$status = SectionAccessDecision::REQUIRE_LOGIN === $siteDecision ? Response::HTTP_UNAUTHORIZED : Response::HTTP_FORBIDDEN;
			$denied = $this->json(['error' => 'Access denied.'], $status);
			$denied->headers->set('Cache-Control', 'private, no-store, max-age=0');

			return $denied;
		}

		$directory = $this->directories->findEnabledBySiteAndSlug($siteId, $directorySlug);
		if (!$directory instanceof DirectoryDefinition) {
			return $this->json(['error' => 'Directory not found.'], Response::HTTP_NOT_FOUND);
		}

		$this->cacheTags->add($this->cacheTag->listing($siteId, 'ct_'.$directory->getContentTypeSlug()));

		$result = $this->publishedContext->runLiveOnly(fn (): array => $this->queryService->query($directory, $request->query->all(), bypassSharedCache: $isRestricted));

		$providerKey = is_string($directory->getMapConfig()['providerKey'] ?? null) ? $directory->getMapConfig()['providerKey'] : 'osm_leaflet';
		$provider = $this->mapProviders->get($providerKey);
		if (null !== $provider) {
			$result['mapProviderConfig'] = $provider->getClientConfig($directory);
		}

		$response = $this->json($result);
		if ($isRestricted) {
			$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
		}

		return $response;
	}
}
