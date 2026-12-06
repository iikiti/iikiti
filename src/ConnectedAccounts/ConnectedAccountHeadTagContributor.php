<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Repository\ConnectedAccountSiteLinkRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\HeadTagRegistry;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Contributes inert, consent-gated `<head>` tag payloads for site-linked
 * Connected Accounts (e.g., GA4, GTM) with server-side deduplication via HeadTagRegistry.
 */
final readonly class ConnectedAccountHeadTagContributor implements PageRenderContributorInterface
{
	private const string CACHE_PREFIX = 'iikiti_connected_head_tags_v1_';

	public function __construct(
		private ConnectedAccountSiteLinkRepository $siteLinks,
		private ConnectedAccountRepository $accounts,
		private ConnectedAccountProviderRegistry $providers,
		private HeadTagRegistry $headTagRegistry,
		private ?ProfilerTimer $timer = null,
		#[Autowire(service: 'cache.database')]
		private ?CacheItemPoolInterface $cache = null,
		private ?DatabaseCacheManager $cacheManager = null,
	) {
	}

	#[\Override]
	public function contribute(
		Request $request,
		?Site $site,
		?DbObject $object,
		Template $template,
		bool $editorMode,
		array $state,
	): ?PageRenderContribution {
		$run = fn (): ?PageRenderContribution => $this->doContribute($request, $site, $object, $template, $editorMode, $state);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.render.connected_accounts', $run, 'iikiti.render') :
			$run();
	}

	/** @param array<string,mixed> $state */
	private function doContribute(
		Request $request,
		?Site $site,
		?DbObject $object,
		Template $template,
		bool $editorMode,
		array $state,
	): ?PageRenderContribution {
		if ($editorMode || !$site instanceof Site || null === $site->getId()) {
			return null;
		}

		$siteId = (int) $site->getId();
		$candidates = $this->resolveDescriptorsForSite($siteId);
		if ([] === $candidates) {
			return null;
		}

		$tags = [];
		foreach ($candidates as $candidate) {
			// Always claim per request so later page contributors cannot emit duplicate tags.
			if (!$this->headTagRegistry->claim($candidate['dedupProvider'], $candidate['resourceId'])) {
				continue;
			}
			$tags[] = $candidate['descriptor'];
		}

		if ([] === $tags) {
			return null;
		}

		return new PageRenderContribution(
			headHtml: ['<script defer src="/js/connected-head-loader.js"></script>'],
			jsonBlocks: [
				'iikiti-connected-head-tags' => [
					'tags' => $tags,
				],
			],
		);
	}

	/**
	 * @return list<array{dedupProvider:string,resourceId:string,descriptor:array<string,mixed>}>
	 */
	private function resolveDescriptorsForSite(int $siteId): array
	{
		$cacheItem = null;
		if (null !== $this->cache && null !== $this->cacheManager && $this->cacheManager->isCachingEnabled([])) {
			try {
				$linkGen = $this->cacheManager->getGeneration(ConnectedAccountSiteLink::class);
				$accountGen = $this->cacheManager->getGeneration(ConnectedAccount::class);
				$propGen = $this->cacheManager->getGeneration(ObjectProperty::class);
				$key = sprintf('%s%d_l%d_a%d_p%d', self::CACHE_PREFIX, $siteId, $linkGen, $accountGen, $propGen);
				$cacheItem = $this->cache->getItem($key);
				if ($cacheItem->isHit()) {
					$cached = $cacheItem->get();
					if (is_array($cached)) {
						/** @var list<array{dedupProvider:string,resourceId:string,descriptor:array<string,mixed>}> $cached */
						return $cached;
					}
				}
			} catch (\Throwable) {
				$cacheItem = null;
			}
		}

		try {
			$links = $this->siteLinks->findEnabledForSite($siteId, headTagOnly: true);
		} catch (\Doctrine\DBAL\Exception\TableNotFoundException) {
			return [];
		}

		$candidates = [];
		if ([] !== $links) {
			$accountIds = array_values(array_unique(array_map(
				static fn (ConnectedAccountSiteLink $link): int => $link->getAccountId(),
				$links,
			)));
			$accountsById = [];
			foreach ($this->accounts->findBy(['id' => $accountIds]) as $account) {
				if (null !== $account->getId()) {
					$accountsById[(int) $account->getId()] = $account;
				}
			}

			foreach ($links as $link) {
				$account = $accountsById[$link->getAccountId()] ?? null;
				if (!$account instanceof ConnectedAccount || !$this->providers->has($account->getProvider())) {
					continue;
				}
				$descriptor = $this->providers->get($account->getProvider())->buildHeadTagDescriptor($link);
				if (null === $descriptor) {
					continue;
				}
				$candidates[] = [
					'dedupProvider' => $descriptor->dedupProvider,
					'resourceId' => $descriptor->resourceId,
					'descriptor' => $descriptor->toArray(),
				];
			}
		}

		if (null !== $cacheItem) {
			try {
				$cacheItem->set($candidates);
				$cacheItem->expiresAfter($this->cacheManager->getBootstrapTtl());
				$this->cache->save($cacheItem);
			} catch (\Throwable) {
				// Best-effort cache write.
			}
		}

		return $candidates;
	}
}
