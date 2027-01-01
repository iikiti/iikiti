<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineStepResponse;
use iikiti\CMS\Pipeline\Registry\PipelineActionRegistry;
use iikiti\CMS\Pipeline\Runtime\InteractivePipelineRunner;
use iikiti\CMS\Pipeline\Service\PipelineCatalogCache;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Pipeline\PipelineRepository;
use iikiti\CMS\Repository\Pipeline\PipelineVersionRepository;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/pipelines')]
final class PublicPipelineController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PipelineRepository $pipelineRepository,
		private readonly PipelineVersionRepository $versionRepository,
		private readonly PipelineCatalogCache $catalogCache,
		private readonly PipelineActionRegistry $actionRegistry,
		private readonly InteractivePipelineRunner $interactiveRunner,
		private readonly ?SectionAccessEvaluator $sectionAccessEvaluator = null,
		#[Autowire(service: 'limiter.pipeline_interactive_public')]
		private readonly ?RateLimiterFactory $interactiveLimiter = null,
	) {
	}

	#[Route('/frontend-manifest', name: 'api_public_pipelines_frontend_manifest', methods: ['GET'])]
	public function frontendManifest(Request $request): JsonResponse
	{
		if (!SiteRegistry::hasCurrent()) {
			$empty = new JsonResponse(['error' => 'Site context required.'], Response::HTTP_NOT_FOUND);
			$empty->headers->set('Cache-Control', 'private, no-store');

			return $empty;
		}

		$site = SiteRegistry::getCurrent();
		if (null !== $this->sectionAccessEvaluator) {
			$user = $this->getUser();
			$decision = $this->sectionAccessEvaluator->evaluateSiteDefault($user instanceof User ? $user : null, $site);
			if (SectionAccessDecision::REQUIRE_LOGIN === $decision) {
				return new JsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'private, no-store']);
			}
			if (SectionAccessDecision::DENY_FORBIDDEN === $decision) {
				return new JsonResponse(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN, ['Cache-Control' => 'private, no-store']);
			}
		}

		$siteId = (int) $site->getId();

		$manifest = $this->catalogCache->getForSite($siteId, 'frontend_manifest', function () use ($siteId): array {
			$pipelines = $this->pipelineRepository->findBy([
				'siteId' => [$siteId, 0],
				'executionMode' => PipelineExecutionMode::FRONTEND->value,
				'enabled' => true,
			]);

			// Site-over-global shadowing by definition_key
			$shadowedDefKeys = [];
			foreach ($pipelines as $p) {
				if ($p->getSiteId() === $siteId && null !== $p->getDefinitionKey()) {
					$shadowedDefKeys[$p->getDefinitionKey()] = true;
				}
			}

			$selected = [];
			$versionIds = [];
			foreach ($pipelines as $p) {
				if (0 === $p->getSiteId() && null !== $p->getDefinitionKey() && isset($shadowedDefKeys[$p->getDefinitionKey()])) {
					continue;
				}
				if (null !== $p->getCurrentVersionId()) {
					$selected[] = $p;
					$versionIds[] = $p->getCurrentVersionId();
				}
			}

			$versionsById = [];
			if ([] !== $versionIds) {
				foreach ($this->versionRepository->findBy(['id' => array_values(array_unique($versionIds))]) as $v) {
					if (null !== $v->getId()) {
						$versionsById[$v->getId()] = $v;
					}
				}
			}

			$compiled = [];
			foreach ($selected as $pipeline) {
				$version = $versionsById[(int) $pipeline->getCurrentVersionId()] ?? null;
				if (null === $version) {
					continue;
				}

				$graph = PipelineGraph::fromArray($version->getGraphJson());
				$compiled[] = [
					'slug' => $pipeline->getSlug(),
					'version' => $version->getVersionNumber(),
					'hash' => $version->getGraphHash(),
					'triggers' => $version->getTriggerKeys(),
					'nodes' => array_map(fn ($n): array => [
						'id' => $n->id,
						'key' => $n->key,
						'kind' => $n->kind->value,
						'config' => $this->sanitizeFrontendNodeConfig($n->key, $n->config),
					], $graph->nodes),
					'edges' => array_map(static fn ($e): array => [
						'sourceNodeId' => $e->sourceNodeId,
						'sourceSocket' => $e->sourceSocket,
						'targetNodeId' => $e->targetNodeId,
						'targetSocket' => $e->targetSocket,
					], $graph->edges),
				];
			}

			return $compiled;
		});

		$etag = hash('sha256', json_encode($manifest, \JSON_THROW_ON_ERROR));
		$response = new JsonResponse(['siteId' => $siteId, 'pipelines' => $manifest]);
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			$response->headers->set('Cache-Control', 'private, no-store');
			$response->setVary(['Host', 'X-SITE-HOST', 'Cookie', 'Authorization']);

			return $response;
		}
		$response->setEtag($etag);
		$response->setPublic();
		$response->setMaxAge(60);
		$response->setVary(['Host', 'X-SITE-HOST']);
		if ($response->isNotModified($request)) {
			return $response;
		}

		return $response;
	}

	#[Route('/interactive/{slug}', name: 'api_public_pipelines_interactive', methods: ['GET', 'POST'])]
	public function interactive(string $slug, Request $request): JsonResponse
	{
		if (!SiteRegistry::hasCurrent()) {
			return new JsonResponse(['error' => 'Site context required.'], Response::HTTP_NOT_FOUND);
		}

		$site = SiteRegistry::getCurrent();
		$siteId = (int) $site->getId();
		if (null !== $this->sectionAccessEvaluator) {
			$user = $this->getUser();
			$decision = $this->sectionAccessEvaluator->evaluateSiteDefault($user instanceof User ? $user : null, $site);
			if (SectionAccessDecision::REQUIRE_LOGIN === $decision) {
				return new JsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'private, no-store']);
			}
			if (SectionAccessDecision::DENY_FORBIDDEN === $decision) {
				return new JsonResponse(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN, ['Cache-Control' => 'private, no-store']);
			}
		}

		if (null !== $this->interactiveLimiter) {
			$limit = $this->interactiveLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1);
			if (!$limit->isAccepted()) {
				$retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());

				return new JsonResponse(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) $retryAfter, 'Cache-Control' => 'private, no-store']);
			}
		}

		$pipeline = $this->pipelineRepository->findOneBySiteAndSlug($siteId, $slug) ??
			$this->pipelineRepository->findOneBySiteAndSlug(0, $slug);

		if (null === $pipeline || !$pipeline->isEnabled() || PipelineExecutionMode::INTERACTIVE->value !== $pipeline->getExecutionMode()) {
			return new JsonResponse(['error' => 'Interactive pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		$versionId = $pipeline->getCurrentVersionId();
		$version = null !== $versionId ? $this->entityManager->find(PipelineVersion::class, $versionId) : null;
		if (null === $version) {
			return new JsonResponse(['error' => 'Pipeline has no published version.'], Response::HTTP_NOT_FOUND);
		}

		$graph = PipelineGraph::fromArray($version->getGraphJson());
		$fingerprint = hash('sha256', $version->getGraphHash().':'.$siteId);
		$isAuthenticated = null !== $this->getUser();
		$flowToken = null;

		if ('POST' === $request->getMethod()) {
			// Same-origin / Sec-Fetch-Site CSRF guard for public interactive POSTs
			$secFetchSite = strtolower($request->headers->get('Sec-Fetch-Site') ?? '');
			if ('' !== $secFetchSite && !in_array($secFetchSite, ['same-origin', 'same-site', 'none'], true)) {
				return new JsonResponse(['error' => 'Cross-site request rejected.'], Response::HTTP_FORBIDDEN);
			}

			$body = json_decode($request->getContent(), true);
			if (!is_array($body)) {
				return new JsonResponse(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
			}
			$flowToken = is_string($body['flowToken'] ?? null) ? $body['flowToken'] : '';
			if (1 !== preg_match('/^[0-9a-f]{32}$/', $flowToken)) {
				return new JsonResponse(['error' => 'Missing or invalid flowToken.'], Response::HTTP_CONFLICT);
			}
			$flowKey = sprintf('interactive.%d.%s.%s', $siteId, $pipeline->getSlug(), $flowToken);
			$nonce = is_string($body['stepNonce'] ?? null) ? $body['stepNonce'] : '';
			$submission = is_array($body['submission'] ?? null) ? $body['submission'] : [];
			$stepResponse = $this->interactiveRunner->submitStep(
				flowKey: $flowKey,
				siteId: $siteId,
				graph: $graph,
				policyFingerprint: $fingerprint,
				stepNonce: $nonce,
				submission: $submission,
				allowInternalOnly: false,
				isAuthenticated: $isAuthenticated,
			);
		} else {
			$flowToken = bin2hex(random_bytes(16));
			$flowKey = sprintf('interactive.%d.%s.%s', $siteId, $pipeline->getSlug(), $flowToken);
			$stepResponse = $this->interactiveRunner->start(
				flowKey: $flowKey,
				siteId: $siteId,
				graph: $graph,
				policyFingerprint: $fingerprint,
				allowInternalOnly: false,
				isAuthenticated: $isAuthenticated,
			);
		}

		$status = match ($stepResponse->errorCode) {
			'access_denied' => Response::HTTP_FORBIDDEN,
			'authentication_required' => Response::HTTP_UNAUTHORIZED,
			'too_many_attempts' => Response::HTTP_TOO_MANY_REQUESTS,
			'invalid_step_nonce', 'policy_changed', 'session_expired' => Response::HTTP_CONFLICT,
			default => PipelineStepResponse::TYPE_ERROR === $stepResponse->type ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK,
		};

		$response = new JsonResponse([
			'type' => $stepResponse->type,
			'nodeId' => $stepResponse->nodeId,
			'flowToken' => $flowToken,
			'stepNonce' => $stepResponse->stepNonce,
			'payload' => $stepResponse->payload,
			'redirectUrl' => $stepResponse->redirectUrl,
			'errorCode' => $stepResponse->errorCode,
			'errorMessage' => $stepResponse->errorMessage,
		], $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	/**
	 * Strips secret reference fields and internal/admin-only keys before exposing node configs publicly.
	 *
	 * @param array<string, mixed> $config
	 *
	 * @return array<string, mixed>
	 */
	private function sanitizeFrontendNodeConfig(string $nodeKey, array $config): array
	{
		$descriptor = $this->actionRegistry->get($nodeKey);
		$blocked = null !== $descriptor ? $descriptor->secretReferenceFields : [];
		$blocked = array_merge($blocked, ['_notes', '_adminNote', 'credentialRef', 'secretRef']);

		$sanitized = [];
		foreach ($config as $k => $v) {
			if (in_array($k, $blocked, true) || str_starts_with($k, '_')) {
				continue;
			}
			$sanitized[$k] = $v;
		}

		return $sanitized;
	}
}
