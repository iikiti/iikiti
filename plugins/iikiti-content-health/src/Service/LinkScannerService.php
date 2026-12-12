<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\NavigationMenuItem;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Dto\ExtractedLink;
use iikiti\Extension\ContentHealth\Dto\LinkCheckResult;
use iikiti\Extension\ContentHealth\Entity\ContentHealthBrokenLink;
use iikiti\Extension\ContentHealth\Entity\ContentHealthLinkScan;
use Symfony\Component\Lock\LockFactory;

/**
 * Orchestrates site-scoped broken-link scans across Pages, Reusable Blocks,
 * Navigation Menus, and Custom Content Entries with deduplicated external
 * checks, flap suppression, and audit logging.
 */
final readonly class LinkScannerService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private SiteRepository $sites,
		private PluginActivationChecker $activationChecker,
		private ContentHealthSettings $settings,
		private ContentLinkExtractor $extractor,
		private InternalLinkChecker $internalChecker,
		private ExternalLinkChecker $externalChecker,
		private AuditRecorder $audit,
		private PublishedContentContext $publishedContext,
		private ?LockFactory $lockFactory = null,
	) {
	}

	public function scanSite(int $siteId, string $triggerType = 'scheduled', string $scope = 'all'): ?ContentHealthLinkScan
	{
		$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return null;
		}

		$lock = $this->lockFactory?->createLock(sprintf('content_health_link_scan_%d', $siteId), 600.0);
		if (null !== $lock && !$lock->acquire()) {
			return null;
		}

		$scan = new ContentHealthLinkScan($siteId, $triggerType);
		$scan->setStatus(ContentHealthLinkScan::STATUS_RUNNING)->
			setStartedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$this->entityManager->persist($scan);
		$this->entityManager->flush();

		try {
			$siteSettings = $this->settings->forSite($site);
			$siteHosts = $this->resolveSiteHosts($site);
			$livePageMap = $this->internalChecker->loadLivePagePathMap($siteId);

			SiteRegistry::pushSite($site);
			try {
				/** @var list<ExtractedLink> $extracted */
				$extracted = $this->publishedContext->runLiveOnly(fn (): array => $this->extractAllLinksForSite($siteHosts));
			} finally {
				SiteRegistry::popSite();
			}

			$sourcesSeen = [];
			$externalCache = [];
			$externalCount = 0;
			$externalCapped = false;
			$brokenCount = 0;
			$checkedCount = 0;
			$stillBrokenHashes = [];
			$seenPairKeys = [];
			/** @var array<string, ContentHealthBrokenLink> $inMemoryBroken */
			$inMemoryBroken = [];
			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

			foreach ($extracted as $link) {
				$sourcesSeen[$link->sourceType.':'.$link->sourceId] = true;
				if ('internal' === $scope && ContentHealthBrokenLink::SCOPE_EXTERNAL === $link->scope) {
					continue;
				}
				if ('external' === $scope && ContentHealthBrokenLink::SCOPE_INTERNAL === $link->scope) {
					continue;
				}

				$urlHash = hash('sha256', substr($link->targetUrl, 0, 2048));
				$key = $link->sourceType.':'.$link->sourceId.':'.$urlHash;
				if (isset($seenPairKeys[$key])) {
					continue;
				}
				$seenPairKeys[$key] = true;

				if (ContentHealthBrokenLink::SCOPE_EXTERNAL === $link->scope) {
					if (!$siteSettings['external_link_scanning_enabled']) {
						continue;
					}
					if (!isset($externalCache[$link->targetUrl])) {
						if ($externalCount >= $siteSettings['max_external_urls_per_scan']) {
							$externalCapped = true;
							continue;
						}
						++$externalCount;
						$externalCache[$link->targetUrl] = $this->externalChecker->checkUrl(
							$link->targetUrl,
							$siteSettings['excluded_external_domains'],
						);
					}
					$result = $externalCache[$link->targetUrl];
				} else {
					$result = $this->internalChecker->checkPath($siteId, $link->targetUrl, $livePageMap);
				}

				++$checkedCount;

				if (!$result->ok) {
					$entity = $this->recordBrokenLink($siteId, $scan, $link, $result, $siteSettings['transient_failure_threshold'], $now, $inMemoryBroken, $key);
					$stillBrokenHashes[$key] = true;
					if (ContentHealthBrokenLink::STATUS_OPEN === $entity->getStatus()) {
						++$brokenCount;
					}
				}
			}

			// Auto-resolve previously open links strictly within the scanned scope (never resolve skipped/capped scopes)
			$openLinks = $this->entityManager->getRepository(ContentHealthBrokenLink::class)->findBy([
				'siteId' => $siteId,
				'status' => ContentHealthBrokenLink::STATUS_OPEN,
			]);
			foreach ($openLinks as $existing) {
				if ('internal' === $scope && ContentHealthBrokenLink::SCOPE_EXTERNAL === $existing->getLinkScope()) {
					continue;
				}
				if ('external' === $scope && ContentHealthBrokenLink::SCOPE_INTERNAL === $existing->getLinkScope()) {
					continue;
				}
				if (ContentHealthBrokenLink::SCOPE_EXTERNAL === $existing->getLinkScope() && (!$siteSettings['external_link_scanning_enabled'] || $externalCapped)) {
					continue;
				}
				$key = $existing->getSourceType().':'.$existing->getSourceId().':'.$existing->getUrlHash();
				if (!isset($stillBrokenHashes[$key])) {
					$existing->setStatus(ContentHealthBrokenLink::STATUS_RESOLVED)->
						setConsecutiveFailures(0)->
						setResolvedAt($now)->
						setLastCheckedAt($now);
				}
			}

			$scan->setStatus(ContentHealthLinkScan::STATUS_COMPLETED)->
				setFinishedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->
				setSourcesScanned(count($sourcesSeen))->
				setLinksChecked($checkedCount)->
				setBrokenCount($brokenCount);
			$this->entityManager->flush();

			$this->audit->record(
				action: 'health_scan_run',
				summary: sprintf('Completed %s link scan for site #%d (%d checked, %d broken)', $triggerType, $siteId, $checkedCount, $brokenCount),
				objectType: 'ContentHealthLinkScan',
				objectId: $scan->getId(),
				details: ['sourcesScanned' => count($sourcesSeen), 'linksChecked' => $checkedCount, 'brokenCount' => $brokenCount],
				siteId: $siteId,
				actorType: in_array($triggerType, ['scheduled', 'cli'], true) ? 'system' : 'user',
			);
		} catch (\Throwable $e) {
			$scan->setStatus(ContentHealthLinkScan::STATUS_FAILED)->
				setFinishedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->
				setErrorMessage(substr($e->getMessage(), 0, 2000));
			$this->entityManager->flush();
		} finally {
			$lock?->release();
		}

		return $scan;
	}

	/**
	 * @param list<string> $siteHosts
	 *
	 * @return list<ExtractedLink>
	 */
	private function extractAllLinksForSite(array $siteHosts): array
	{
		$links = [];

		foreach ($this->entityManager->getRepository(Page::class)->findAll() as $page) {
			$id = $page->getId();
			if (null === $id) {
				continue;
			}
			$tree = $page->getDynamicBlocksForLocale(null, draft: false) ?? [];
			if ([] !== $tree) {
				$links = array_merge($links, $this->extractor->extractFromBlockTree(
					'page',
					(int) $id,
					$page->getTitle(),
					$page->getPagePath(),
					$tree,
					$siteHosts,
				));
			}
		}

		foreach ($this->entityManager->getRepository(ReusableBlock::class)->findAll() as $block) {
			$id = $block->getId();
			if (null === $id) {
				continue;
			}
			$tree = $this->decodeTree($this->getObjectProp($block, 'blocks'));
			if ([] !== $tree) {
				$links = array_merge($links, $this->extractor->extractFromBlockTree(
					'reusable_block',
					(int) $id,
					(string) ($this->getObjectProp($block, 'name') ?? 'Reusable block'),
					null,
					$tree,
					$siteHosts,
				));
			}
		}

		foreach ($this->entityManager->getRepository(NavigationMenuItem::class)->findAll() as $item) {
			$id = $item->getId();
			if (null === $id) {
				continue;
			}
			$url = $this->getObjectProp($item, 'url');
			if (is_string($url) && '' !== trim($url)) {
				$classified = $this->extractor->classify(
					'navigation_menu',
					(int) $id,
					(string) ($this->getObjectProp($item, 'name') ?? 'Menu item'),
					null,
					null,
					$url,
					$siteHosts,
				);
				if (null !== $classified) {
					$links[] = $classified;
				}
			}
		}

		foreach ($this->entityManager->getRepository(CustomContentEntry::class)->findAll() as $entry) {
			$id = $entry->getId();
			if (null === $id) {
				continue;
			}
			$tree = $this->decodeTree($this->getObjectProp($entry, 'blocks'));
			if ([] !== $tree) {
				$links = array_merge($links, $this->extractor->extractFromBlockTree(
					'custom_content_entry',
					(int) $id,
					(string) ($this->getObjectProp($entry, 'name') ?? 'Custom entry'),
					null,
					$tree,
					$siteHosts,
				));
			}
		}

		return $links;
	}

	private function getObjectProp(DbObject $object, string $name): mixed
	{
		foreach ($object->getProperties() as $prop) {
			if ($prop->getName() === $name) {
				return $prop->getValue();
			}
		}

		return null;
	}

	/**
	 * @param array<string, ContentHealthBrokenLink> $inMemoryBroken
	 */
	private function recordBrokenLink(
		int $siteId,
		ContentHealthLinkScan $scan,
		ExtractedLink $link,
		LinkCheckResult $result,
		int $transientThreshold,
		\DateTimeImmutable $now,
		array &$inMemoryBroken,
		string $pairKey,
	): ContentHealthBrokenLink {
		$urlHash = hash('sha256', substr($link->targetUrl, 0, 2048));
		$existing = $inMemoryBroken[$pairKey] ?? $this->entityManager->getRepository(ContentHealthBrokenLink::class)->findOneBy([
			'siteId' => $siteId,
			'sourceType' => $link->sourceType,
			'sourceId' => $link->sourceId,
			'urlHash' => $urlHash,
		]);

		if ($existing instanceof ContentHealthBrokenLink) {
			$failures = $existing->getConsecutiveFailures() + 1;
			$existing->setConsecutiveFailures($failures)->
				setHttpStatus($result->httpStatus)->
				setFailureReason($result->failureReason ?? 'unknown')->
				setLastCheckedAt($now)->
				setLastScanId($scan->getId());
			if (ContentHealthBrokenLink::STATUS_RESOLVED === $existing->getStatus() && (!$result->transient || $failures >= $transientThreshold)) {
				$existing->setStatus(ContentHealthBrokenLink::STATUS_OPEN)->setResolvedAt(null);
			}
			$inMemoryBroken[$pairKey] = $existing;

			return $existing;
		}

		$entity = new ContentHealthBrokenLink(
			$siteId,
			$link->sourceType,
			$link->sourceId,
			$link->targetUrl,
			$link->scope,
			$result->failureReason ?? 'unknown',
		);
		$entity->setSourceTitle($link->sourceTitle)->
			setSourcePath($link->sourcePath)->
			setBlockId($link->blockId)->
			setHttpStatus($result->httpStatus)->
			setLastScanId($scan->getId());
		if ($result->transient && $transientThreshold > 1) {
			$entity->setStatus(ContentHealthBrokenLink::STATUS_RESOLVED);
		}
		$this->entityManager->persist($entity);
		$inMemoryBroken[$pairKey] = $entity;

		return $entity;
	}

	/** @return array<string, mixed> */
	private function decodeTree(mixed $raw): array
	{
		if (is_array($raw)) {
			return $raw;
		}
		if (is_string($raw) && '' !== trim($raw)) {
			try {
				$decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);

				return is_array($decoded) ? $decoded : [];
			} catch (\JsonException) {
				return [];
			}
		}

		return [];
	}

	/** @return list<string> */
	private function resolveSiteHosts(Site $site): array
	{
		$hosts = [];
		$domain = $this->getObjectProp($site, 'domain');
		if (is_string($domain) && '' !== trim($domain)) {
			$hosts[] = strtolower(trim($domain));
		}
		$aliases = $this->getObjectProp($site, 'domains');
		if (is_array($aliases)) {
			foreach ($aliases as $a) {
				if (is_string($a) && '' !== trim($a)) {
					$hosts[] = strtolower(trim($a));
				}
			}
		}

		return array_values(array_unique($hosts));
	}
}
