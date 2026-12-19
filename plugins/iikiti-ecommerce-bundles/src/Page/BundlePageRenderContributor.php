<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Page;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\EcommerceBundles\BlockType\BundleBlockTypeProvider;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;
use Symfony\Component\HttpFoundation\Request;

/**
 * Loads `/plugin-assets/iikiti-ecommerce-bundles/dist/storefront.js` only on
 * storefront pages that actually render a bundle or upsell block.
 */
final readonly class BundlePageRenderContributor implements PageRenderContributorInterface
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
		if ($editorMode || null === $site || !$this->activationChecker->isActiveForSite(EcommerceBundlesBundle::PLUGIN_SLUG, $site)) {
			return null;
		}

		if (!$this->containsBundleBlock($state)) {
			return null;
		}

		return new PageRenderContribution(headHtml: [
			sprintf('<script type="module" src="/plugin-assets/%s/dist/storefront.js"></script>', EcommerceBundlesBundle::PLUGIN_SLUG),
		]);
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private function containsBundleBlock(array $state): bool
	{
		$regionTrees = $state['region_trees'] ?? null;
		if (!is_array($regionTrees)) {
			return false;
		}

		foreach ($regionTrees as $tree) {
			if (is_array($tree) && $this->walkNodes($tree)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<mixed> $nodes
	 */
	private function walkNodes(array $nodes): bool
	{
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}
			$type = $node['type'] ?? null;
			if (is_string($type) && in_array($type, BundleBlockTypeProvider::ALL_TYPES, true)) {
				return true;
			}
			$children = $node['children'] ?? null;
			if (is_array($children) && $this->walkNodes($children)) {
				return true;
			}
		}

		return false;
	}
}
