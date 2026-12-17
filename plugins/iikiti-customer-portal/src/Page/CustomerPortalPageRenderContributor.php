<?php

declare(strict_types=1);

namespace iikiti\Extension\CustomerPortal\Page;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\Extension\CustomerPortal\BlockType\CustomerPortalBlockTypeProvider;
use iikiti\Extension\CustomerPortal\CustomerPortalBundle;
use Symfony\Component\HttpFoundation\Request;

/**
 * Injects Customer Portal design-token CSS (and progressive-enhancement ESM
 * script when interactive portal blocks are present) only on storefront pages
 * that actually contain a `portal_*` block.
 */
final readonly class CustomerPortalPageRenderContributor implements PageRenderContributorInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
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
		if ($editorMode || null === $site || !$this->activationChecker->isActiveForSite(CustomerPortalBundle::PLUGIN_SLUG, $site)) {
			return null;
		}

		$foundTypes = $this->collectPortalBlockTypes($state);
		if ([] === $foundTypes) {
			return null;
		}

		$slug = CustomerPortalBundle::PLUGIN_SLUG;
		$headHtml = [
			sprintf('<link rel="stylesheet" href="/plugin-assets/%s/dist/portal.css">', $slug),
		];

		$needsJs = false;
		foreach ($foundTypes as $type) {
			if (CustomerPortalBlockTypeProvider::BLOCK_PAYWALL !== $type) {
				$needsJs = true;
				break;
			}
		}
		if ($needsJs) {
			$headHtml[] = sprintf('<script type="module" src="/plugin-assets/%s/dist/portal.js"></script>', $slug);
		}

		return new PageRenderContribution(headHtml: $headHtml);
	}

	/**
	 * @param array<string,mixed> $state
	 *
	 * @return list<string>
	 */
	private function collectPortalBlockTypes(array $state): array
	{
		$found = [];
		$regionTrees = $state['region_trees'] ?? null;
		if (is_array($regionTrees)) {
			foreach ($regionTrees as $tree) {
				if (is_array($tree)) {
					$this->walkNodes($tree, $found);
				}
			}
		}

		$renderContext = $state['render_context'] ?? null;
		if ($renderContext instanceof BlockRenderContext) {
			foreach ($renderContext->dynamicBlocks as $tree) {
				if (is_array($tree)) {
					$this->walkNodes($tree, $found);
				}
			}
		}

		return array_values(array_keys($found));
	}

	/**
	 * @param array<mixed>       $nodes
	 * @param array<string,true> $found
	 */
	private function walkNodes(array $nodes, array &$found): void
	{
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}
			$type = $node['type'] ?? null;
			if (is_string($type) && in_array($type, CustomerPortalBlockTypeProvider::ALL_TYPES, true)) {
				$found[$type] = true;
			}
			$children = $node['children'] ?? null;
			if (is_array($children)) {
				$this->walkNodes($children, $found);
			}
		}
	}
}
