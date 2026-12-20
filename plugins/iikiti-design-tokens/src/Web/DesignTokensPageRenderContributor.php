<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\DesignTokens\Service\DesignTokenAssetCompiler;
use Symfony\Component\HttpFoundation\Request;

/**
 * Emits the content-hashed external design tokens stylesheet link (and optional
 * same-origin WOFF2 font preload links) after theme stylesheets in `<head>`.
 */
final readonly class DesignTokensPageRenderContributor implements PageRenderContributorInterface
{
	public const string PLUGIN_SLUG = 'iikiti-design-tokens';

	public function __construct(
		private DesignTokenAssetCompiler $compiler,
		private ?PluginActivationChecker $activationChecker = null,
		private ?ProfilerTimer $timer = null,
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
		if (null === $site) {
			return null;
		}
		if (null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return null;
		}

		$run = fn (): ?PageRenderContribution => $this->buildContribution($site);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.design_tokens.contribute', $run, 'iikiti.render') :
			$run();
	}

	private function buildContribution(Site $site): ?PageRenderContribution
	{
		$compiled = $this->compiler->resolveForRender($site);
		if (null === $compiled) {
			return null;
		}

		$headHtml = [];
		$seenTokens = [];
		foreach ($compiled['verifiedFontFaces'] as $face) {
			$token = (string) ($face['publicToken'] ?? '');
			if (1 !== preg_match('/^[a-f0-9]{64}$/D', $token) || isset($seenTokens[$token])) {
				continue;
			}
			$seenTokens[$token] = true;
			$headHtml[] = sprintf(
				'<link rel="preload" as="font" type="font/woff2" href="/assets/%s/original" crossorigin>',
				$token,
			);
			if (count($seenTokens) >= 2) {
				break;
			}
		}

		$headHtml[] = sprintf(
			'<link rel="stylesheet" href="%s">',
			htmlspecialchars($compiled['href'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
		);

		return new PageRenderContribution(
			headHtml: $headHtml,
			templateVars: ['design_token_fonts' => $compiled['typographyFonts'] ?? []],
		);
	}
}
