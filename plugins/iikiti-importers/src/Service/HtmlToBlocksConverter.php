<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\Extension\Importers\Dto\ImportOptions;

/**
 * Converts HTML body content into iikiti Block Editor block trees (`heading`,
 * `image`, `text`) using DOMDocument with LIBXML_NONET, clamps H1 to H2 per
 * CoreBlockTypeProvider, links ingested DAM asset IDs, and sanitizes all text
 * blocks via BlockTreeSanitizer.
 */
final readonly class HtmlToBlocksConverter
{
	public function __construct(
		private BlockTreeSanitizer $blockTreeSanitizer,
	) {
	}

	/**
	 * @param array<string, int>    $assetMapByUrl Maps original image URL or relative path -> DAM asset ID
	 * @param array<string, string> $assetUrlByUrl Maps original image URL or relative path -> DAM public URL
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	public function convert(
		string $html,
		string $bodyMode = ImportOptions::BODY_MODE_BLOCKS,
		array $assetMapByUrl = [],
		array $assetUrlByUrl = [],
		string $regionId = 'main',
	): array {
		$trimmed = trim($html);
		if ('' === $trimmed) {
			return [$regionId => []];
		}

		// Strip WordPress Gutenberg block comments before parsing.
		$cleaned = (string) preg_replace('/<!--\s*\/?wp:[^>]*-->/', '', $trimmed);

		if (ImportOptions::BODY_MODE_SINGLE_TEXT === $bodyMode) {
			$rewritten = $this->rewriteInlineImages($cleaned, $assetUrlByUrl);
			$tree = [
				$regionId => [
					$this->makeTextBlock($rewritten),
				],
			];

			/** @var array<string, list<array<string, mixed>>> */
			return $this->blockTreeSanitizer->sanitizeTree($tree);
		}

		$dom = new \DOMDocument('1.0', 'UTF-8');
		$previousErrors = libxml_use_internal_errors(true);
		try {
			$wrapped = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="__imp_root__">'.$cleaned.'</div></body></html>';
			$dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previousErrors);
		}

		$root = $dom->getElementById('__imp_root__');
		if (!$root instanceof \DOMElement) {
			return [$regionId => []];
		}

		$blocks = [];
		/** @var list<string> $htmlBuffer */
		$htmlBuffer = [];

		foreach ($root->childNodes as $node) {
			if ($node instanceof \DOMText) {
				$text = trim($node->textContent);
				if ('' !== $text) {
					$htmlBuffer[] = '<p>'.htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p>';
				}
				continue;
			}

			if (!$node instanceof \DOMElement) {
				continue;
			}

			$tag = strtolower($node->tagName);

			// Headings -> heading block (plain textContent; H1 clamped to H2).
			if (in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
				$this->flushTextBuffer($blocks, $htmlBuffer);
				$rawLevel = (int) substr($tag, 1);
				$level = (string) max(2, min(6, $rawLevel));
				$text = trim($node->textContent);
				if ('' !== $text) {
					$blocks[] = $this->makeHeadingBlock($level, $text);
				}
				continue;
			}

			// Standalone <img>
			if ('img' === $tag) {
				$this->flushTextBuffer($blocks, $htmlBuffer);
				$imgBlock = $this->makeImageBlock($node, '', $assetMapByUrl);
				if (null !== $imgBlock) {
					$blocks[] = $imgBlock;
				}
				continue;
			}

			// <figure> containing an <img>
			if ('figure' === $tag) {
				$imgs = $node->getElementsByTagName('img');
				$firstImg = $imgs->item(0);
				if ($firstImg instanceof \DOMElement) {
					$this->flushTextBuffer($blocks, $htmlBuffer);
					$captions = $node->getElementsByTagName('figcaption');
					$captionText = $captions->item(0) instanceof \DOMElement ? trim($captions->item(0)->textContent) : '';
					$imgBlock = $this->makeImageBlock($firstImg, $captionText, $assetMapByUrl);
					if (null !== $imgBlock) {
						$blocks[] = $imgBlock;
					}
					continue;
				}
			}

			// Rewrite any embedded <img> URLs inside container/paragraph markup
			foreach ($node->getElementsByTagName('img') as $embeddedImg) {
				$src = trim($embeddedImg->getAttribute('src'));
				if ('' !== $src && isset($assetUrlByUrl[$src])) {
					$embeddedImg->setAttribute('src', $assetUrlByUrl[$src]);
				}
			}

			$serialized = $dom->saveHTML($node);
			if (is_string($serialized) && '' !== trim($serialized)) {
				$htmlBuffer[] = $serialized;
			}
		}

		$this->flushTextBuffer($blocks, $htmlBuffer);

		/** @var array<string, list<array<string, mixed>>> */
		return $this->blockTreeSanitizer->sanitizeTree([$regionId => $blocks]);
	}

	/**
	 * @param list<array<string, mixed>> $blocks
	 * @param list<string>               $htmlBuffer
	 */
	private function flushTextBuffer(array &$blocks, array &$htmlBuffer): void
	{
		if ([] === $htmlBuffer) {
			return;
		}
		$combined = trim(implode("\n", $htmlBuffer));
		$htmlBuffer = [];
		if ('' !== $combined) {
			$blocks[] = $this->makeTextBlock($combined);
		}
	}

	/** @return array<string, mixed> */
	private function makeHeadingBlock(string $level, string $text): array
	{
		return [
			'id' => 'blk_'.bin2hex(random_bytes(6)),
			'type' => 'heading',
			'content' => [
				'level' => $level,
				'text' => $text,
			],
			'style' => ['base' => []],
			'children' => [],
		];
	}

	/** @return array<string, mixed> */
	private function makeTextBlock(string $html): array
	{
		return [
			'id' => 'blk_'.bin2hex(random_bytes(6)),
			'type' => 'text',
			'content' => [
				'content' => $html,
			],
			'style' => ['base' => []],
			'children' => [],
		];
	}

	/**
	 * @param array<string, int> $assetMapByUrl
	 *
	 * @return array<string, mixed>|null
	 */
	private function makeImageBlock(\DOMElement $img, string $caption, array $assetMapByUrl): ?array
	{
		$src = trim($img->getAttribute('src'));
		$alt = trim($img->getAttribute('alt'));

		if ('' === $src) {
			return null;
		}

		$assetId = $assetMapByUrl[$src] ?? null;
		if (null !== $assetId && $assetId > 0) {
			$source = ['source' => 'asset', 'assetId' => $assetId, 'url' => ''];
		} else {
			$safeUrl = UriHelper::sanitizeWebUrl($src);
			if (null === $safeUrl) {
				return null;
			}
			$source = ['source' => 'external', 'assetId' => null, 'url' => $safeUrl];
		}

		return [
			'id' => 'blk_'.bin2hex(random_bytes(6)),
			'type' => 'image',
			'content' => [
				'source' => $source,
				'alt' => $alt,
				'caption' => $caption,
				'decorative' => '' === $alt,
				'sizes' => '100vw',
				'loading' => 'lazy',
				'fetchpriority' => 'auto',
			],
			'style' => ['base' => []],
			'children' => [],
		];
	}

	/** @param array<string, string> $assetUrlByUrl */
	private function rewriteInlineImages(string $html, array $assetUrlByUrl): string
	{
		if ([] === $assetUrlByUrl) {
			return $html;
		}

		return strtr($html, $assetUrlByUrl);
	}
}
