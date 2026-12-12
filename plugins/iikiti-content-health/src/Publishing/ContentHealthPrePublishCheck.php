<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Publishing;

use iikiti\CMS\Content\Publishing\PrePublishCheckInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use iikiti\Extension\ContentHealth\Service\WcagBlockTreeAnalyzer;

/**
 * Enforces structural WCAG 2.2 AA checks server-side when a site configures
 * `wcagMode = strict`, preventing API callers from bypassing editor checks.
 */
final readonly class ContentHealthPrePublishCheck implements PrePublishCheckInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private ContentHealthSettings $settings,
		private WcagBlockTreeAnalyzer $analyzer,
	) {
	}

	#[\Override]
	public function check(
		DbObject $object,
		?Site $site,
		?User $actor,
		string $transition,
		array $context = [],
	): array {
		if (!$object instanceof Page) {
			return [];
		}
		$resolvedSite = $site;
		if (null === $resolvedSite && SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$resolvedSite = SiteRegistry::getCurrent();
		}
		if (!$resolvedSite instanceof Site || null === $resolvedSite->getId()) {
			return [];
		}
		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $resolvedSite)) {
			return [];
		}

		$siteSettings = $this->settings->forSite($resolvedSite);
		if ('strict' !== $siteSettings['wcag_mode']) {
			return [];
		}

		$locale = is_string($context['content_locale'] ?? null) && '' !== trim($context['content_locale']) ?
			trim($context['content_locale']) :
			null;
		$tree = $object->getDynamicBlocksForLocale($locale, draft: true) ?? $object->getDynamicBlocksForLocale($locale, draft: false) ?? [];
		if ([] === $tree) {
			return [];
		}

		return $this->analyzer->analyze($tree, 1, (int) $resolvedSite->getId());
	}
}
