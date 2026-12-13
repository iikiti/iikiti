<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\Cache\Edge\CdnPurgerRegistry;
use iikiti\CMS\Cache\Edge\EdgeCacheSettings;
use iikiti\CMS\Cache\Edge\PurgeContext;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Url\UriHelper;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/site/{siteId}/edge-cache', requirements: ['siteId' => '\d+'])]
final readonly class SiteEdgeCacheController
{
	private const int MAX_MANUAL_PURGE_TAGS = 100;
	private const int MAX_MANUAL_PURGE_URLS = 50;

	public function __construct(
		private SiteRepository $sites,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
		private EntityManagerInterface $entityManager,
		private CdnPurgerRegistry $purgerRegistry,
		private CacheTagInvalidator $invalidator,
		private ?SecretsApi $secretsApi = null,
		private ?SudoModeGuard $sudoModeGuard = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('', name: 'api_site_edge_cache_get', methods: ['GET'])]
	public function get(int $siteId): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		$settings = EdgeCacheSettings::fromSite($site);
		$data = $settings->toArray();
		$data['availableProviders'] = $this->purgerRegistry->listProviders();
		$data['purgers'] = array_map(function (array $entry) use ($site): array {
			$entry['hasSecret'] = null !== $this->secretsApi && $this->secretsApi->has($site, EdgeCacheSettings::secretKey($entry['provider']));

			return $entry;
		}, $data['purgers']);

		return new JsonResponse($data);
	}

	#[Route('', name: 'api_site_edge_cache_update', methods: ['PUT'])]
	public function update(int $siteId, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		$this->sudoModeGuard?->requireRecentAuthentication();
		$previous = EdgeCacheSettings::fromSite($site);
		$previousUrls = [];
		foreach ($previous->purgers as $prevEntry) {
			if (is_string($prevEntry['config']['url'] ?? null)) {
				$previousUrls[$prevEntry['provider']] = $prevEntry['config']['url'];
			}
		}
		$payload = $this->decodeJsonBody($request);

		$validatedPurgers = [];
		$rawPurgers = $payload['purgers'] ?? [];
		if (!is_array($rawPurgers)) {
			throw new BadRequestHttpException('purgers must be a list.');
		}
		foreach ($rawPurgers as $entry) {
			if (!is_array($entry) || !is_string($entry['provider'] ?? null)) {
				throw new BadRequestHttpException('Each purger entry requires a provider string.');
			}
			$provider = trim($entry['provider']);
			if (!$this->purgerRegistry->has($provider)) {
				throw new BadRequestHttpException(sprintf('Unknown CDN purger provider "%s".', $provider));
			}
			$config = is_array($entry['config'] ?? null) ? $entry['config'] : [];
			try {
				$normalizedConfig = $this->purgerRegistry->get($provider)->validateConfig($config);
			} catch (\InvalidArgumentException $exception) {
				throw new BadRequestHttpException($exception->getMessage(), $exception);
			}

			$newUrl = is_string($normalizedConfig['url'] ?? null) ? $normalizedConfig['url'] : null;
			if (null !== $newUrl && isset($previousUrls[$provider]) && $previousUrls[$provider] !== $newUrl) {
				if (!is_string($entry['secret'] ?? null) || '' === $entry['secret']) {
					throw new BadRequestHttpException('Re-entering the purger secret is required when changing the endpoint URL.');
				}
			}

			if (array_key_exists('secret', $entry) && null !== $this->secretsApi) {
				$secret = $entry['secret'];
				if (is_string($secret) && '' !== $secret) {
					$this->secretsApi->set($site, EdgeCacheSettings::secretKey($provider), $secret);
				} elseif (null === $secret || '' === $secret) {
					$this->secretsApi->delete($site, EdgeCacheSettings::secretKey($provider));
				}
			}

			$validatedPurgers[] = [
				'provider' => $provider,
				'enabled' => true === ($entry['enabled'] ?? true),
				'config' => $normalizedConfig,
			];
		}

		$payload['purgers'] = $validatedPurgers;
		$next = EdgeCacheSettings::fromArray($payload);
		$next->applyToSite($site);
		$this->entityManager->flush();

		// One-time purgeAll when enabling edge caching to clear untagged cached assets.
		if (!$previous->enabled && $next->enabled) {
			$this->invalidator->purgeAll($siteId);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Updated edge cache settings for site #%d', $siteId),
			action: 'edge_cache_settings_updated',
			objectType: 'Site',
			objectId: $siteId,
			details: [
				'enabled' => $next->enabled,
				'providers' => array_column($validatedPurgers, 'provider'),
			],
			siteId: $siteId,
		);

		return $this->get($siteId);
	}

	#[Route('/test', name: 'api_site_edge_cache_test', methods: ['POST'])]
	public function test(int $siteId, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		$payload = $this->decodeJsonBody($request);
		$provider = is_string($payload['provider'] ?? null) ? trim($payload['provider']) : '';
		if ('' === $provider || !$this->purgerRegistry->has($provider)) {
			throw new BadRequestHttpException('A valid purger provider is required.');
		}

		$settings = EdgeCacheSettings::fromSite($site);
		$config = [];
		foreach ($settings->purgers as $entry) {
			if ($entry['provider'] === $provider) {
				$config = $entry['config'];
				break;
			}
		}

		$secrets = $this->secretsApi;
		$context = new PurgeContext(
			$site,
			$config,
			null !== $secrets ? static function () use ($secrets, $site, $provider): ?string {
				$val = $secrets->get($site, EdgeCacheSettings::secretKey($provider));

				return is_string($val) ? $val : null;
			} : null,
		);

		$result = $this->purgerRegistry->get($provider)->testConnection($context);

		return new JsonResponse($result->toArray(), $result->success ? Response::HTTP_OK : Response::HTTP_BAD_GATEWAY);
	}

	#[Route('/purge', name: 'api_site_edge_cache_purge', methods: ['POST'])]
	public function purge(int $siteId, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		$payload = $this->decodeJsonBody($request);

		if (true === ($payload['all'] ?? false)) {
			$this->invalidator->purgeAll($siteId, highPriority: true);
			$this->auditRecorder?->record(
				summary: sprintf('Purged all edge cache entries for site #%d', $siteId),
				action: 'edge_cache_purged',
				objectType: 'Site',
				objectId: $siteId,
				details: ['scope' => 'all'],
				siteId: $siteId,
			);

			return new JsonResponse(['queued' => true, 'scope' => 'all'], Response::HTTP_ACCEPTED);
		}

		$rawTags = $payload['tags'] ?? [];
		if (is_array($rawTags) && [] !== $rawTags) {
			$tags = array_values(array_filter(
				$rawTags,
				static fn (mixed $tag): bool => is_string($tag) && CacheTag::isValid($tag),
			));
			if ([] === $tags || count($tags) > self::MAX_MANUAL_PURGE_TAGS) {
				throw new BadRequestHttpException(sprintf('Provide between 1 and %d valid cache tags.', self::MAX_MANUAL_PURGE_TAGS));
			}
			$this->invalidator->invalidate($siteId, $tags, highPriority: true);
			$this->auditRecorder?->record(
				summary: sprintf('Purged %d edge cache tag(s) for site #%d', count($tags), $siteId),
				action: 'edge_cache_purged',
				objectType: 'Site',
				objectId: $siteId,
				details: ['scope' => 'tags', 'count' => count($tags)],
				siteId: $siteId,
			);

			return new JsonResponse(['queued' => true, 'scope' => 'tags', 'count' => count($tags)], Response::HTTP_ACCEPTED);
		}

		$rawUrls = $payload['urls'] ?? [];
		if (is_array($rawUrls) && [] !== $rawUrls) {
			$configuredDomain = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
			$allowedHost = is_string($configuredDomain) && '' !== trim($configuredDomain) ?
				strtolower(trim($configuredDomain)) :
				strtolower($request->getHost());
			$urls = [];
			foreach ($rawUrls as $url) {
				if (!is_string($url) || '' === trim($url)) {
					continue;
				}
				$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, ['https', 'http'], allowCredentials: false, allowFragment: false);
				if (null === $parsed) {
					throw new BadRequestHttpException('Purge URLs must be valid HTTP(S) URLs.');
				}
				$port = $parsed->getPort();
				$expectedPort = 'https' === $parsed->getScheme() ? 443 : 80;
				if (null !== $port && $port !== $expectedPort) {
					throw new BadRequestHttpException('Purge URLs must use the standard HTTP(S) port.');
				}
				$host = strtolower((string) $parsed->getAsciiHost());
				if ('' === $host || $host !== $allowedHost) {
					throw new BadRequestHttpException('Purge URLs must match the configured site host.');
				}
				$urls[] = trim($url);
			}
			if ([] === $urls || count($urls) > self::MAX_MANUAL_PURGE_URLS) {
				throw new BadRequestHttpException(sprintf('Provide between 1 and %d valid URLs.', self::MAX_MANUAL_PURGE_URLS));
			}
			$this->invalidator->purgeUrls($siteId, $urls);
			$this->auditRecorder?->record(
				summary: sprintf('Purged %d edge cache URL(s) for site #%d', count($urls), $siteId),
				action: 'edge_cache_purged',
				objectType: 'Site',
				objectId: $siteId,
				details: ['scope' => 'urls', 'count' => count($urls)],
				siteId: $siteId,
			);

			return new JsonResponse(['queued' => true, 'scope' => 'urls', 'count' => count($urls)], Response::HTTP_ACCEPTED);
		}

		throw new BadRequestHttpException('Specify all=true, tags, or urls to purge.');
	}

	private function resolveAuthorizedSite(int $siteId): Site
	{
		$site = $this->sites->find($siteId);
		if (!$site instanceof Site) {
			throw new NotFoundHttpException(sprintf('Site %d not found.', $siteId));
		}

		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			throw new AccessDeniedHttpException('You do not have permission to manage edge caching for this site.');
		}

		return $site;
	}

	/** @return array<string,mixed> */
	private function decodeJsonBody(Request $request): array
	{
		try {
			$decoded = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new BadRequestHttpException('Invalid JSON request body.', $exception);
		}

		if (!is_array($decoded)) {
			throw new BadRequestHttpException('JSON body must be an object.');
		}

		return $decoded;
	}
}
