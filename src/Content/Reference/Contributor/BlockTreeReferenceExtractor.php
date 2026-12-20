<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference\Contributor;

use iikiti\CMS\Content\LinkGraph\CoreContentLinkExtractor;
use iikiti\CMS\Content\LinkGraph\ExtractedLink;
use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorRegistry;
use iikiti\CMS\Url\UriHelper;

/**
 * Shared helper that walks CMS block trees and emits normalized cross-entity
 * dependency edges for internal links, navigation menus, query blocks, forms,
 * and product bundles (excluding `synced_component`, which is federated from
 * `reusable_block_usages`).
 */
final class BlockTreeReferenceExtractor
{
	/** @var list<string> */
	private const STATIC_PREFIXES = ['/media/', '/build/', '/assets/', '/api/', '/admin', '/_profiler', '/_wdt'];

	public function __construct(
		private readonly CoreContentLinkExtractor $linkExtractor,
		private readonly ReferenceContributorRegistry $registry,
	) {
	}

	/**
	 * @param array<mixed> $tree
	 *
	 * @return list<ExtractedReference>
	 */
	public function extractFromTree(
		string $sourceType,
		int $sourceId,
		int $siteId,
		array $tree,
		string $basePath,
		bool $isDraft,
	): array {
		$edges = [];

		// 1. Internal links via CoreContentLinkExtractor
		$links = $this->linkExtractor->extractFromBlockTree($sourceType, $sourceId, '', null, $tree);
		foreach ($links as $link) {
			if (ExtractedLink::SCOPE_INTERNAL !== $link->scope) {
				continue;
			}
			$edge = $this->resolveInternalLink($link->url, $siteId, $basePath, $link->blockId, $isDraft);
			if (null !== $edge) {
				$edges[] = $edge;
			}
		}

		// 2. Structured block references (navigation, query, form, ecommerce_bundle_builder)
		$walk = function (array $nodes, string $prefix) use (&$walk, &$edges, $siteId, $isDraft): void {
			foreach ($nodes as $idx => $node) {
				if (!is_array($node)) {
					continue;
				}
				$blockId = is_string($node['id'] ?? null) && '' !== $node['id'] ? $node['id'] : (string) $idx;
				$type = is_string($node['type'] ?? null) ? strtolower($node['type']) : '';
				$content = is_array($node['content'] ?? null) ? $node['content'] : [];
				$nodePath = sprintf('%s.node[%s]', $prefix, $blockId);

				if ('navigation' === $type) {
					$slug = is_string($content['menuSlug'] ?? null) ? trim($content['menuSlug']) : '';
					$location = is_string($content['location'] ?? null) ? trim($content['location']) : '';
					$lookupKey = '' !== $slug ? $slug : $location;
					if ('' !== $lookupKey) {
						$ref = $this->registry->resolveByKey('navigation_menu', $lookupKey, $siteId);
						$edges[] = new ExtractedReference(
							targetType: 'navigation_menu',
							targetId: null !== $ref ? $ref->id : $lookupKey,
							relationType: 'menu_block',
							fieldPath: $nodePath.'.content.menuSlug',
							isDraft: $isDraft,
							isBroken: null === $ref,
							brokenReason: null === $ref ? 'target_not_found' : null,
							targetKey: $lookupKey,
						);
					}
				} elseif ('query' === $type) {
					$objectType = is_string($content['objectType'] ?? null) ? trim($content['objectType']) : '';
					if ('' !== $objectType && str_starts_with(strtolower($objectType), 'ct_')) {
						$ctSlug = substr($objectType, 3);
						$ref = $this->registry->resolveByKey('content_type', $ctSlug, $siteId);
						$edges[] = new ExtractedReference(
							targetType: 'content_type',
							targetId: null !== $ref ? $ref->id : $ctSlug,
							relationType: 'query_block',
							fieldPath: $nodePath.'.content.objectType',
							isDraft: $isDraft,
							isBroken: null === $ref,
							brokenReason: null === $ref ? 'target_not_found' : null,
							targetKey: $ctSlug,
						);
					} elseif ('product' === EntityReferenceTypeAliases::normalize($objectType)) {
						$filters = is_array($content['filters'] ?? null) ? $content['filters'] : [];
						if (isset($filters['productId']) && is_scalar($filters['productId']) && '' !== (string) $filters['productId']) {
							$edges[] = new ExtractedReference(
								targetType: 'product',
								targetId: (string) $filters['productId'],
								relationType: 'query_block',
								fieldPath: $nodePath.'.content.filters.productId',
								isDraft: $isDraft,
							);
						}
					}
				} elseif ('form' === $type) {
					$action = is_string($content['action'] ?? null) ? trim($content['action']) : '';
					$formSlug = $this->extractFormSlugFromAction($action);
					if (null !== $formSlug) {
						$ref = $this->registry->resolveByKey('form', $formSlug, $siteId);
						$edges[] = new ExtractedReference(
							targetType: 'form',
							targetId: null !== $ref ? $ref->id : $formSlug,
							relationType: 'form_embed',
							fieldPath: $nodePath.'.content.action',
							isDraft: $isDraft,
							isBroken: null === $ref,
							brokenReason: null === $ref ? 'target_not_found' : null,
							targetKey: $formSlug,
						);
					}
				} elseif ('ecommerce_bundle_builder' === $type) {
					$bundleId = $content['bundleId'] ?? null;
					if (is_scalar($bundleId) && '' !== (string) $bundleId) {
						$edges[] = new ExtractedReference(
							targetType: 'product_bundle',
							targetId: (string) $bundleId,
							relationType: 'bundle_component',
							fieldPath: $nodePath.'.content.bundleId',
							isDraft: $isDraft,
						);
					}
				}

				if (is_array($node['children'] ?? null)) {
					$walk($node['children'], $nodePath.'.children');
				}
			}
		};

		foreach ($tree as $region => $regionNodes) {
			if (is_array($regionNodes)) {
				$walk($regionNodes, sprintf('%s.%s', $basePath, (string) $region));
			}
		}

		return $edges;
	}

	public function resolveInternalLink(
		string $rawUrl,
		int $siteId,
		string $basePath,
		?string $blockId,
		bool $isDraft,
	): ?ExtractedReference {
		$path = UriHelper::extractPath(trim($rawUrl));
		if (null === $path || '' === $path || '/' === $path) {
			return null;
		}
		foreach (self::STATIC_PREFIXES as $prefix) {
			if (str_starts_with($path, $prefix)) {
				return null;
			}
		}

		$fieldPath = null !== $blockId && '' !== $blockId ?
			sprintf('%s.node[%s].link', $basePath, $blockId) :
			$basePath.'.link';

		$targetKey = ltrim($path, '/');
		$ref = $this->registry->resolveInternalPath($targetKey, $siteId);
		if (null !== $ref) {
			return new ExtractedReference(
				targetType: $ref->type,
				targetId: $ref->id,
				relationType: 'link',
				fieldPath: $fieldPath,
				isDraft: $isDraft,
				targetKey: $targetKey,
			);
		}

		return new ExtractedReference(
			targetType: 'internal_path',
			targetId: $targetKey,
			relationType: 'link',
			fieldPath: $fieldPath,
			isDraft: $isDraft,
			isBroken: true,
			brokenReason: 'target_not_found',
			targetKey: $targetKey,
		);
	}

	private function extractFormSlugFromAction(string $action): ?string
	{
		if ('' === $action) {
			return null;
		}
		if (1 === preg_match('#/api/forms/(?:submit|public)/([A-Za-z0-9_-]+)#', $action, $matches)) {
			return $matches[1];
		}

		return null;
	}
}
