<?php

declare(strict_types=1);

namespace iikiti\CMS\MessageHandler;

use iikiti\CMS\Cache\Edge\CdnPurgerRegistry;
use iikiti\CMS\Cache\Edge\EdgeCacheSettings;
use iikiti\CMS\Cache\Edge\PurgeContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Message\PurgeCacheTagsMessage;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Processes post-commit CDN/edge cache purge messages.
 *
 * Re-invalidates server-side RenderedFragmentCache entries BEFORE calling CDN
 * purgers to close the pre-commit fragment-repopulation race window.
 */
#[AsMessageHandler]
final readonly class PurgeCacheTagsHandler
{
	public function __construct(
		private SiteRepository $sites,
		private CdnPurgerRegistry $purgerRegistry,
		private ?RenderedFragmentCache $renderedFragmentCache = null,
		private ?SecretsApi $secretsApi = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	public function __invoke(PurgeCacheTagsMessage $message): void
	{
		// Step 1: Re-invalidate server-side fragments post-commit before triggering CDN refetches.
		if ($message->purgeAll || ([] === $message->tags && $message->fanOutAllSites)) {
			$this->renderedFragmentCache?->invalidateCmsDependencies();
		} elseif ([] !== $message->tags) {
			$this->renderedFragmentCache?->invalidateTags($message->tags);
		}

		$targetSites = $this->resolveTargetSites($message);
		if ([] === $targetSites) {
			return;
		}

		$seenTargets = [];
		$tags = array_values(array_unique($message->tags));
		$urls = array_values(array_unique($message->urls));

		foreach ($targetSites as $site) {
			$settings = EdgeCacheSettings::fromSite($site);
			if (!$settings->enabled) {
				continue;
			}

			foreach ($settings->enabledPurgers() as $entry) {
				$provider = $entry['provider'];
				if (!$this->purgerRegistry->has($provider)) {
					continue;
				}

				// Only dedupe across sites for shared-zone providers on tag/URL purges.
				// Site-specific purgers (varnish, webhook, log) and purgeAll must run per site.
				$isSharedZoneDedupe = !$message->purgeAll && in_array($provider, ['cloudflare', 'fastly'], true);
				if ($isSharedZoneDedupe) {
					$dedupeKey = $provider.':'.hash('sha256', (string) json_encode($entry['config']));
					if (isset($seenTargets[$dedupeKey])) {
						continue;
					}
					$seenTargets[$dedupeKey] = true;
				}

				$purger = $this->purgerRegistry->get($provider);
				$context = $this->buildContext($site, $provider, $entry['config']);

				if ($message->purgeAll) {
					$this->handleResult($purger->purgeAll($context), $site, 'all');
					continue;
				}

				if ([] !== $tags) {
					$chunkSize = max(1, $purger->maxTagsPerRequest());
					foreach (array_chunk($tags, $chunkSize) as $chunk) {
						$this->handleResult($purger->purgeTags($context, $chunk), $site, 'tags');
					}
				}

				if ([] !== $urls) {
					$this->handleResult($purger->purgeUrls($context, $urls), $site, 'urls');
				}
			}
		}
	}

	/** @return list<Site> */
	private function resolveTargetSites(PurgeCacheTagsMessage $message): array
	{
		if ($message->fanOutAllSites || 0 === $message->siteId) {
			return $this->sites->findAll();
		}

		$site = $this->sites->find($message->siteId);

		return $site instanceof Site ? [$site] : [];
	}

	/** @param array<string,mixed> $config */
	private function buildContext(Site $site, string $provider, array $config): PurgeContext
	{
		$secrets = $this->secretsApi;

		return new PurgeContext(
			$site,
			$config,
			null !== $secrets ? static function () use ($secrets, $site, $provider): ?string {
				$val = $secrets->get($site, EdgeCacheSettings::secretKey($provider));

				return is_string($val) ? $val : null;
			} : null,
		);
	}

	private function handleResult(\iikiti\CMS\Cache\Edge\PurgeResult $result, Site $site, string $scope): void
	{
		if ($result->success) {
			return;
		}

		$this->logger?->warning('CDN cache purge failed.', [
			'provider' => $result->provider,
			'site_id' => $site->getId(),
			'scope' => $scope,
			'http_status' => $result->httpStatus,
			'retryable' => $result->retryable,
			'error' => $result->error,
		]);

		if ($result->retryable) {
			throw new \RuntimeException(sprintf('Retryable CDN purge failure (%s): %s', $result->provider, (string) $result->error));
		}
	}
}
