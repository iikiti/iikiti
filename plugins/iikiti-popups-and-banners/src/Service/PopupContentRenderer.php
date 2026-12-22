<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Service;

use iikiti\CMS\Consent\EmbedConsentGateInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use iikiti\CMS\Web\BlockEditor\Render\CustomCssCollector;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use Symfony\Component\HttpFoundation\Request;

/**
 * Renders a `PopupCampaign` block tree into CSP-safe `{ html, css }` parts
 * with zero inline `<style>` tags in the HTML payload.
 */
final readonly class PopupContentRenderer
{
	public function __construct(
		private BlockRenderer $blockRenderer,
		private ?EmbedConsentGateInterface $embedConsentGate = null,
	) {
	}

	/**
	 * @param array<string, mixed>|null $blocksOverride Optional variant block tree override
	 *
	 * @return array{html: string, css: string}
	 */
	public function render(PopupCampaign $campaign, ?Site $site, ?Request $request = null, ?array $blocksOverride = null): array
	{
		$blocks = $blocksOverride ?? $campaign->getBlocks();
		/** @var list<array<string, mixed>> $mainTree */
		$mainTree = is_array($blocks['main'] ?? null) ? array_values($blocks['main']) : [];
		if ([] === $mainTree) {
			return ['html' => '', 'css' => ''];
		}

		$customCss = new CustomCssCollector();
		$context = new BlockRenderContext(
			editorMode: false,
			canEdit: false,
			site: $site,
			object: $campaign,
			request: $request,
			customCssCollector: $customCss,
		);

		$rawHtml = $this->blockRenderer->renderRegionTree($mainTree, $context);
		$extractedStyles = [];

		// Strip <style> tags (responsive + custom block CSS) into the separate `css` channel
		// so the client runtime applies them safely via CSSStyleSheet / adoptedStyleSheets.
		$cleanHtml = (string) preg_replace_callback(
			'#<style\b[^>]*>(.*?)</style>#is',
			static function (array $matches) use (&$extractedStyles): string {
				$chunk = trim($matches[1]);
				if ('' !== $chunk) {
					$extractedStyles[] = $chunk;
				}

				return '';
			},
			$rawHtml,
		);

		$collectorCss = trim($customCss->stylesheet());
		if ('' !== $collectorCss) {
			$extractedStyles[] = $collectorCss;
		}

		$css = implode("\n", array_values(array_unique($extractedStyles)));

		return [
			'html' => trim($cleanHtml),
			'css' => $css,
		];
	}

	public function containsEmbed(string $html): bool
	{
		return '' !== $html && false !== stripos($html, '<iframe');
	}

	/**
	 * Apply EmbedConsentGateInterface strictly AFTER any caching layer.
	 */
	public function applyEmbedConsent(string $html, PopupCampaign $campaign, ?Site $site, ?Request $request): string
	{
		if (null === $this->embedConsentGate || !$this->containsEmbed($html)) {
			return $html;
		}

		return $this->embedConsentGate->wrapEmbedHtml(
			html: $html,
			providerKey: 'popup_embed',
			sourceUrl: sprintf('/_iikiti/popups/render/%s', $campaign->getSlug()),
			site: $site,
			request: $request,
			metadata: ['campaignId' => $campaign->getId(), 'slug' => $campaign->getSlug()],
		);
	}
}
