<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\DigitalAsset\Publish\DigitalAssetDeliveryGuardInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\DigitalAssetCollection;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\BrandPortal\Entity\BrandPortal;
use iikiti\Extension\DesignTokens\Service\DesignTokenResolver;
use iikiti\Extension\DesignTokens\Service\DtcgConverter;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Resolves a {@see BrandPortal} into a public-safe Brand Kit DTO, optionally
 * syncing palettes/typography/font-faces from `iikiti-design-tokens`, sanitizing
 * guidelines markdown against XSS, batch-loading logos/collections, and failing
 * closed on private, expired, cross-tenant, or guarded DAM assets.
 */
final readonly class BrandKitResolver
{
	/**
	 * @param iterable<DigitalAssetDeliveryGuardInterface> $deliveryGuards
	 */
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private ?DesignTokenResolver $designTokenResolver = null,
		private ?DtcgConverter $dtcgConverter = null,
		#[AutowireIterator('iikiti.digital_asset_delivery_guard')]
		private iterable $deliveryGuards = [],
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function resolvePublicKit(BrandPortal $portal, Site $site): array
	{
		$siteId = (int) ($site->getId() ?? 0);
		$tokens = $this->resolveTokens($portal, $site);
		$encodedSlug = urlencode($portal->getSlug());

		// Batch-load logo assets to avoid N+1 queries.
		$logoIds = [];
		foreach ($portal->getLogoAssets() as $logoEntry) {
			if ($logoEntry['assetId'] > 0) {
				$logoIds[] = $logoEntry['assetId'];
			}
		}
		$logoById = [];
		if ([] !== $logoIds) {
			/** @var list<AbstractDigitalAsset> $foundLogos */
			$foundLogos = $this->entityManager->getRepository(AbstractDigitalAsset::class)->findBy(['id' => array_values(array_unique($logoIds))]);
			foreach ($foundLogos as $asset) {
				$aid = (int) ($asset->getId() ?? 0);
				if ($aid > 0) {
					$logoById[$aid] = $asset;
				}
			}
		}

		$logos = [];
		foreach ($portal->getLogoAssets() as $logoEntry) {
			$asset = $logoById[$logoEntry['assetId']] ?? null;
			if (!$asset instanceof AbstractDigitalAsset || !$this->isAssetPermittedForSite($asset, $site)) {
				continue;
			}
			$aid = (int) ($asset->getId() ?? 0);
			$logos[] = [
				'assetId' => $aid,
				'label' => $logoEntry['label'],
				'usageNote' => $logoEntry['usageNote'] ?? '',
				'backgroundHint' => $logoEntry['backgroundHint'] ?? 'any',
				'mimeType' => $asset->getMimeType(),
				'width' => $asset->getWidth(),
				'height' => $asset->getHeight(),
				'previewUrl' => sprintf('/api/public/brand-portal/assets/%d/preview?portalSlug=%s', $aid, $encodedSlug),
				'downloadUrl' => sprintf('/api/public/brand-portal/assets/%d/download?portalSlug=%s', $aid, $encodedSlug),
			];
		}

		// Batch-load featured collections to avoid N+1 queries.
		$collectionIds = $portal->getFeaturedCollectionIds();
		$collectionsById = [];
		if ([] !== $collectionIds) {
			/** @var list<DigitalAssetCollection> $foundCollections */
			$foundCollections = $this->entityManager->getRepository(DigitalAssetCollection::class)->findBy(['id' => $collectionIds]);
			foreach ($foundCollections as $col) {
				$cid = (int) ($col->getId() ?? 0);
				if ($cid > 0) {
					$collectionsById[$cid] = $col;
				}
			}
		}

		$collections = [];
		foreach ($collectionIds as $collectionId) {
			$collection = $collectionsById[$collectionId] ?? null;
			if (!$collection instanceof DigitalAssetCollection) {
				continue;
			}
			$colSiteId = (int) $collection->getSiteId();
			if (0 !== $colSiteId && $colSiteId !== $siteId) {
				continue;
			}
			$assets = [];
			foreach ($collection->getAssets() as $asset) {
				if (!$this->isAssetPermittedForSite($asset, $site)) {
					continue;
				}
				$assets[] = $this->serializeAssetForPublic($asset, 'portalSlug='.$encodedSlug);
			}
			$collections[] = [
				'id' => (int) ($collection->getId() ?? 0),
				'name' => $collection->getName(),
				'description' => $collection->getDescription(),
				'assets' => $assets,
			];
		}

		return [
			'id' => $portal->getId(),
			'siteId' => $siteId,
			'slug' => $portal->getSlug(),
			'title' => $portal->getTitle(),
			'description' => $portal->getDescription(),
			'guidelinesHtml' => self::sanitizeMarkdownToHtml($portal->getGuidelinesMarkdown() ?? ''),
			'tokens' => $tokens,
			'logos' => $logos,
			'collections' => $collections,
			'presets' => $portal->getPresetSizes(),
			'requireDownloadApproval' => $portal->isRequireDownloadApproval(),
			'watermarkPreviews' => $portal->isWatermarkPreviews(),
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function exportDtcg(BrandPortal $portal, Site $site): ?array
	{
		if (
			!$portal->isSyncDesignTokens() ||
			null === $this->designTokenResolver ||
			null === $this->dtcgConverter ||
			!$this->activationChecker->isActiveForSite('iikiti-design-tokens', $site)
		) {
			return null;
		}

		$resolved = $this->designTokenResolver->resolveForSite($site);

		return $this->dtcgConverter->export($resolved->tokens);
	}

	/**
	 * Fail-closed check for anonymous external delivery on Brand Portals and Share Links:
	 * - Private or rights-expired (`make_private`) assets are NEVER exposed anonymously.
	 * - Asset must belong to `$site`, be global (`site_id = 0`), or have an explicit site grant.
	 * - All registered {@see DigitalAssetDeliveryGuardInterface} guards must allow delivery.
	 */
	public function isAssetPermittedForSite(AbstractDigitalAsset $asset, Site $site): bool
	{
		if ($asset->isEffectivelyPrivate()) {
			return false;
		}

		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return false;
		}

		$assetSiteId = (int) $asset->getSiteId();
		$belongsOrGlobal = (0 === $assetSiteId || $assetSiteId === $siteId);
		if (!$belongsOrGlobal) {
			$hasGrant = false;
			foreach ($asset->getAccessSites() as $grantedSite) {
				if ((int) ($grantedSite->getId() ?? 0) === $siteId) {
					$hasGrant = true;
					break;
				}
			}
			if (!$hasGrant) {
				return false;
			}
		}

		foreach ($this->deliveryGuards as $guard) {
			try {
				$guard->assertCanDeliver($asset, $asset->getChecksum(), $asset->getCurrentVersion());
			} catch (AccessDeniedHttpException) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Checks whether an asset ID is explicitly included in a portal's curated logos
	 * or any of its featured collections.
	 */
	public function isAssetInPortal(int $assetId, BrandPortal $portal): bool
	{
		if ($assetId <= 0) {
			return false;
		}

		foreach ($portal->getLogoAssets() as $logoEntry) {
			if ($logoEntry['assetId'] === $assetId) {
				return true;
			}
		}

		$collectionIds = $portal->getFeaturedCollectionIds();
		if ([] === $collectionIds) {
			return false;
		}

		/** @var list<DigitalAssetCollection> $collections */
		$collections = $this->entityManager->getRepository(DigitalAssetCollection::class)->findBy(['id' => $collectionIds]);
		foreach ($collections as $collection) {
			$colSiteId = (int) $collection->getSiteId();
			if (0 !== $colSiteId && $colSiteId !== $portal->getSiteId()) {
				continue;
			}
			foreach ($collection->getAssets() as $asset) {
				if ((int) ($asset->getId() ?? 0) === $assetId) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function serializeAssetForPublic(AbstractDigitalAsset $asset, string $scopeQuery): array
	{
		$id = (int) ($asset->getId() ?? 0);

		return [
			'id' => $id,
			'title' => $asset->getTitle(),
			'originalName' => $asset->getOriginalName(),
			'mimeType' => $asset->getMimeType(),
			'width' => $asset->getWidth(),
			'height' => $asset->getHeight(),
			'size' => $asset->getSize(),
			'dominantColor' => $asset->getDominantColor(),
			'licenseType' => $asset->getLicenseType(),
			'licenseHolder' => $asset->getLicenseHolder(),
			'previewUrl' => sprintf('/api/public/brand-portal/assets/%d/preview?%s', $id, $scopeQuery),
			'downloadUrl' => sprintf('/api/public/brand-portal/assets/%d/download?%s', $id, $scopeQuery),
		];
	}

	/**
	 * Minimal fail-closed Markdown-to-HTML renderer: escapes all HTML first, then
	 * converts headings, bold, inline code, paragraphs, and strictly http/https/mailto links.
	 */
	public static function sanitizeMarkdownToHtml(string $markdown): string
	{
		$trimmed = trim($markdown);
		if ('' === $trimmed) {
			return '';
		}

		$escaped = htmlspecialchars($trimmed, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
		$lines = preg_split('/\R/', $escaped);
		$lines = is_array($lines) ? $lines : [];
		$out = [];

		foreach ($lines as $line) {
			$t = trim($line);
			if ('' === $t) {
				continue;
			}
			if (1 === preg_match('/^(#{1,4})\s+(.+)$/', $t, $m)) {
				$level = strlen($m[1]);
				$out[] = sprintf('<h%d>%s</h%d>', $level, self::formatInline($m[2]), $level);
				continue;
			}
			$out[] = '<p>'.self::formatInline($t).'</p>';
		}

		return implode("\n", $out);
	}

	private static function formatInline(string $text): string
	{
		$text = (string) preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text);
		$text = (string) preg_replace('/`([^`]+)`/', '<code>$1</code>', $text);
		$text = (string) preg_replace_callback(
			'/\[([^\]]+)\]\(([^)\s]+)\)/',
			static function (array $m): string {
				$url = html_entity_decode($m[2], \ENT_QUOTES, 'UTF-8');
				if (1 !== preg_match('/^(https?:\/\/|mailto:)/i', $url)) {
					return $m[1];
				}
				$safeUrl = htmlspecialchars($url, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

				return sprintf('<a href="%s" rel="noopener noreferrer">%s</a>', $safeUrl, $m[1]);
			},
			$text,
		);

		return $text;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function resolveTokens(BrandPortal $portal, Site $site): ?array
	{
		if (
			$portal->isSyncDesignTokens() &&
			null !== $this->designTokenResolver &&
			$this->activationChecker->isActiveForSite('iikiti-design-tokens', $site)
		) {
			$resolved = $this->designTokenResolver->resolveForSite($site);

			return [
				'source' => 'design-tokens',
				'tokens' => $resolved->tokens,
				'fontFaces' => $resolved->fontFaces,
			];
		}

		$override = $portal->getManualTokensOverride();
		if (null !== $override) {
			return [
				'source' => 'manual',
				'tokens' => $override,
				'fontFaces' => [],
			];
		}

		return null;
	}
}
