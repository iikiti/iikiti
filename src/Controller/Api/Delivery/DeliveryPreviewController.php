<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Delivery;

use iikiti\CMS\Content\Preview\PreviewContextBuilder;
use iikiti\CMS\Content\Preview\PreviewLinkResolver;
use iikiti\CMS\Entity\Content\ContentPreviewLink;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\Delivery\DeliveryBlockTreeNormalizer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves read-only draft/revision/scheduled content overlays to headless
 * preview frontends using cryptographically signed preview credentials.
 *
 * Accepts either:
 * - `Authorization: Bearer prv_<tokenId>.<expiration>.<hash>`
 * - `X-Iikiti-Preview-Token: prv_<tokenId>.<expiration>.<hash>`
 * - `?tokenId=<hex>&_expiration=<ts>&_hash=<sig>`
 *
 * Always fails closed on missing/invalid/expired/revoked/cross-site tokens and
 * marks responses with `_iikiti_preview_response` so ResponseHeaderApplicator
 * and EdgeCacheResponseSubscriber enforce non-overridable no-store/noindex headers.
 */
#[AsController]
final readonly class DeliveryPreviewController
{
	public function __construct(
		private PreviewLinkResolver $previewResolver,
		private PreviewContextBuilder $contextBuilder,
		private DeliveryBlockTreeNormalizer $normalizer,
		private ?ContentTypeDefinitionRepository $contentTypes = null,
	) {
	}

	#[Route('/api/delivery/v1/preview', name: 'api_delivery_v1_preview', methods: ['GET'])]
	public function preview(Request $request): JsonResponse
	{
		// Always set preview response attribute early so even error responses are never cached.
		$request->attributes->set('_iikiti_preview_response', true);

		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0 || IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		$link = $this->resolveLink($request, $site);
		$previewContext = $this->contextBuilder->build($link, $site);
		$target = $previewContext->targetObject;
		$locale = $this->resolveLocale($request, $site);

		$contentPayload = $this->buildContentPayload($target, $previewContext->objectBlocksOverride, $locale, $siteId);

		return new JsonResponse([
			'content' => $contentPayload,
			'preview' => [
				'mode' => $link->getMode(),
				'objectType' => $link->getObjectType(),
				'objectId' => $link->getObjectId(),
				'revisionNumber' => $link->getRevisionNumber(),
				'previewAt' => $link->getPreviewAt()?->format(\DateTimeInterface::ATOM),
				'expiresAt' => $link->getExpiresAt()->format(\DateTimeInterface::ATOM),
				'statusNotice' => $previewContext->statusNotice,
			],
		]);
	}

	private function resolveLink(Request $request, Site $site): ContentPreviewLink
	{
		$headerToken = $request->headers->get('X-Iikiti-Preview-Token');
		if (is_string($headerToken) && '' !== trim($headerToken)) {
			return $this->previewResolver->resolveFromEncodedToken($headerToken, $site, countView: false);
		}

		$auth = $request->headers->get('Authorization');
		if (is_string($auth) && str_starts_with($auth, 'Bearer prv_')) {
			return $this->previewResolver->resolveFromEncodedToken(substr($auth, 7), $site, countView: false);
		}

		$tokenId = $request->query->get('tokenId');
		if (is_string($tokenId) && '' !== trim($tokenId)) {
			return $this->previewResolver->resolveFromRequest($request, trim($tokenId), $site, countView: false);
		}

		throw new NotFoundHttpException('Preview link not found.');
	}

	private function resolveLocale(Request $request, Site $site): ?string
	{
		$raw = $request->query->get('locale');
		$supported = array_map(
			static fn (LocaleTag $tag): string => $tag->getTag(),
			$site->getSupportedContentLocales() ?? [],
		);
		if (is_string($raw) && '' !== trim($raw)) {
			try {
				$parsed = LocaleTag::tryFromString(trim($raw));
			} catch (\InvalidArgumentException) {
				$parsed = null;
			}
			if (null !== $parsed && ([] === $supported || in_array($parsed->getTag(), $supported, true))) {
				return $parsed->getTag();
			}
		}

		return $site->getDefaultLocale()?->getTag() ?? ($supported[0] ?? null);
	}

	/**
	 * @param array<string,mixed>|null $snapshotBlocks
	 *
	 * @return array<string,mixed>
	 */
	private function buildContentPayload(mixed $target, ?array $snapshotBlocks, ?string $locale, int $siteId): array
	{
		if ($target instanceof Page) {
			$regionTree = null !== $snapshotBlocks ?
				$snapshotBlocks :
				(null !== $locale ? ($target->getDynamicBlocksForLocale($locale, true) ?? []) : []);
			$normalized = $this->normalizer->normalizeRegions($regionTree, $locale, $siteId, true);

			return [
				'id' => (string) ($target->getId() ?? ''),
				'type' => 'page',
				'contentType' => 'page',
				'path' => $target->getPagePath() ?? $target->getSlug(),
				'locale' => $locale,
				'title' => $target->getTitle($locale),
				'properties' => [],
				'blocks' => $normalized['blocks'],
				'regions' => $normalized['regions'],
				'seo' => [],
				'included' => ['assetIds' => $normalized['assetIds']],
				'publishedAt' => $target->getPublishAt()?->format(\DateTimeInterface::ATOM),
				'updatedAt' => $target->getCreatedDate()?->format(\DateTimeInterface::ATOM),
			];
		}

		if ($target instanceof CustomContentEntry) {
			$props = $this->extractPublicCustomProperties($target, $siteId);

			return [
				'id' => (string) ($target->getId() ?? ''),
				'type' => $target->getLogicalObjectType(),
				'contentType' => $target->getLogicalObjectType(),
				'path' => $target->getPath() ?? $target->getSlug(),
				'locale' => $locale,
				'title' => $target->getTitle(),
				'properties' => $props,
				'blocks' => [],
				'regions' => [],
				'seo' => [],
				'included' => ['assetIds' => []],
				'publishedAt' => $target->getPublishAt()?->format(\DateTimeInterface::ATOM),
				'updatedAt' => $target->getCreatedDate()?->format(\DateTimeInterface::ATOM),
			];
		}

		throw new NotFoundHttpException('Preview link not found.');
	}

	/** @return array<string,mixed> */
	private function extractPublicCustomProperties(CustomContentEntry $entry, int $siteId): array
	{
		$allowed = [];
		if (null !== $this->contentTypes) {
			$def = $this->contentTypes->findOneBy(['slug' => $entry->getContentTypeSlug(), 'site' => (string) $siteId]);
			if (!$def instanceof ContentTypeDefinition) {
				$def = $this->contentTypes->findOneBy(['slug' => $entry->getContentTypeSlug(), 'site' => '0']);
			}
			if ($def instanceof ContentTypeDefinition) {
				$rawFields = $def->getProperties()->get('fields')?->getValue();
				if (is_array($rawFields)) {
					foreach ($rawFields as $field) {
						if (!is_array($field)) {
							continue;
						}
						if (true === ($field['sensitive'] ?? false) || true === ($field['private'] ?? false)) {
							continue;
						}
						$name = $field['key'] ?? $field['name'] ?? null;
						if (is_string($name) && '' !== $name && !str_starts_with($name, '_')) {
							$allowed[$name] = true;
						}
					}
				}
			}
		}

		// Fail closed to [] when content type definition is missing or declares no public fields.
		if ([] === $allowed) {
			return [];
		}

		$result = [];
		foreach ($entry->getProperties() as $name => $prop) {
			if (str_starts_with($name, '_') || $prop->isSecret() || !isset($allowed[$name])) {
				continue;
			}
			$result[$name] = $prop->getValue();
		}

		return $result;
	}
}
