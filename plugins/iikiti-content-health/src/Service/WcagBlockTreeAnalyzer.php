<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PrePublishCheckViolation;
use iikiti\CMS\Entity\AbstractDigitalAsset;

/**
 * Deterministic server-side WCAG 2.2 AA structural analyzer for block trees.
 * Covers heading-level skips, missing DAM alt text (batch-loaded, zero N+1s),
 * empty interactive elements, and form label associations.
 */
final readonly class WcagBlockTreeAnalyzer
{
	/** @var list<string> */
	private const FORM_INPUT_TYPES = ['input', 'textarea', 'select', 'range', 'checkbox', 'radio'];

	public function __construct(
		private ?EntityManagerInterface $entityManager = null,
	) {
	}

	/**
	 * @param array<string, mixed> $tree Map of regionId => list<BlockNode>
	 *
	 * @return list<PrePublishCheckViolation>
	 */
	public function analyze(array $tree, int $initialHeadingLevel = 1, ?int $siteId = null): array
	{
		$nodes = $this->flattenTree($tree);
		$assetAltMap = $this->batchLoadAssetDefaultAlts($nodes, $siteId);

		$violations = [];
		$lastHeadingLevel = $initialHeadingLevel;
		$navCount = 0;

		foreach ($nodes as $node) {
			$blockId = is_string($node['id'] ?? null) ? $node['id'] : null;
			$type = is_string($node['type'] ?? null) ? strtolower($node['type']) : '';
			$content = is_array($node['content'] ?? null) ? $node['content'] : [];

			if ('heading' === $type) {
				$level = max(1, min(6, (int) ($content['level'] ?? 2)));
				$text = trim($this->extractHeadingText($node));
				if ('' === $text) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_empty_heading',
						severity: PrePublishCheckViolation::SEVERITY_ERROR,
						message: sprintf('Heading block (H%d) is empty.', $level),
						blockId: $blockId,
						criterion: '2.4.6',
					);
				}
				if ($level > $lastHeadingLevel + 1) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_heading_skip',
						severity: PrePublishCheckViolation::SEVERITY_ERROR,
						message: sprintf('Heading level skipped from H%d to H%d.', $lastHeadingLevel, $level),
						blockId: $blockId,
						criterion: '1.3.1',
					);
				}
				$lastHeadingLevel = $level;
			} elseif ('text' === $type) {
				$html = is_string($content['content'] ?? null) ? $content['content'] : '';
				if ('' !== trim($html)) {
					$this->analyzeRichTextHtml($html, $blockId, $lastHeadingLevel, $violations);
				}
			} elseif ('image' === $type) {
				$decorative = (bool) ($content['decorative'] ?? false);
				$alt = is_string($content['alt'] ?? null) ? trim($content['alt']) : '';
				$source = is_array($content['source'] ?? null) ? $content['source'] : [];
				$assetId = isset($source['assetId']) && is_numeric($source['assetId']) ? (int) $source['assetId'] : null;
				// When a DAM assetId is present, resolve defaultAlt authoritatively from the DB
				$defaultAlt = null !== $assetId ?
					($assetAltMap[$assetId] ?? '') :
					(is_string($source['defaultAlt'] ?? null) ? trim($source['defaultAlt']) : '');
				$effectiveAlt = $decorative ? '' : ('' !== $alt ? $alt : $defaultAlt);

				if (!$decorative && '' === $effectiveAlt) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_missing_alt',
						severity: PrePublishCheckViolation::SEVERITY_ERROR,
						message: 'Image block is missing alt text (and has no DAM default alt text). Mark as decorative if purely ornamental.',
						blockId: $blockId,
						criterion: '1.1.1',
					);
				}
				$link = is_string($content['link'] ?? null) ? trim($content['link']) : '';
				if ('' !== $link) {
					$caption = is_string($content['caption'] ?? null) ? trim($content['caption']) : '';
					if ('' === $effectiveAlt && '' === $caption) {
						$violations[] = new PrePublishCheckViolation(
							code: 'wcag_empty_linked_image',
							severity: PrePublishCheckViolation::SEVERITY_ERROR,
							message: 'Linked image has no accessible name (alt text or caption).',
							blockId: $blockId,
							criterion: '2.4.4',
						);
					}
				}
			} elseif ('button' === $type) {
				$label = is_string($content['text'] ?? null) ? trim($content['text']) : '';
				if ('' === $label) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_empty_button',
						severity: PrePublishCheckViolation::SEVERITY_ERROR,
						message: 'Button block has no visible label text.',
						blockId: $blockId,
						criterion: '4.1.2',
					);
				}
			} elseif (in_array($type, self::FORM_INPUT_TYPES, true)) {
				$label = is_string($content['label'] ?? null) ? trim($content['label']) : '';
				if ('' === $label) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_missing_form_label',
						severity: PrePublishCheckViolation::SEVERITY_ERROR,
						message: sprintf('Form %s block is missing an associated label.', $type),
						blockId: $blockId,
						criterion: '1.3.1',
					);
				}
			} elseif ('fieldset' === $type) {
				$children = is_array($node['children'] ?? null) ? $node['children'] : [];
				$hasLegend = false;
				foreach ($children as $child) {
					if (is_array($child) && 'legend' === strtolower((string) ($child['type'] ?? ''))) {
						$legendText = is_array($child['content'] ?? null) && is_string($child['content']['text'] ?? null) ?
							trim($child['content']['text']) :
							'';
						if ('' !== $legendText) {
							$hasLegend = true;
							break;
						}
					}
				}
				if (!$hasLegend) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_fieldset_missing_legend',
						severity: PrePublishCheckViolation::SEVERITY_WARNING,
						message: 'Fieldset block should include a non-empty legend block.',
						blockId: $blockId,
						criterion: '1.3.1',
					);
				}
			} elseif ('navigation' === $type) {
				++$navCount;
				$ariaLabel = is_string($content['ariaLabel'] ?? null) ? trim($content['ariaLabel']) : '';
				if ($navCount > 1 && '' === $ariaLabel) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_nav_missing_label',
						severity: PrePublishCheckViolation::SEVERITY_WARNING,
						message: 'Multiple navigation landmarks should have distinct aria-label values.',
						blockId: $blockId,
						criterion: '1.3.1',
					);
				}
			}
		}

		return $violations;
	}

	/**
	 * @param array<string, mixed> $tree
	 *
	 * @return list<array<string, mixed>>
	 */
	private function flattenTree(array $tree): array
	{
		$flat = [];
		$walk = static function (array $list) use (&$walk, &$flat): void {
			foreach ($list as $node) {
				if (!is_array($node)) {
					continue;
				}
				$flat[] = $node;
				if (is_array($node['children'] ?? null)) {
					$walk($node['children']);
				}
			}
		};

		foreach ($tree as $regionNodes) {
			if (is_array($regionNodes)) {
				$walk($regionNodes);
			}
		}

		return $flat;
	}

	/**
	 * @param array<string, mixed> $node
	 */
	private function extractHeadingText(array $node): string
	{
		$content = is_array($node['content'] ?? null) ? $node['content'] : [];
		$text = is_string($content['text'] ?? null) ? $content['text'] : '';
		if ('' !== trim($text)) {
			return $text;
		}
		$children = is_array($node['children'] ?? null) ? $node['children'] : [];
		$parts = [];
		foreach ($children as $child) {
			if (is_array($child) && is_array($child['content'] ?? null) && is_string($child['content']['text'] ?? null)) {
				$parts[] = $child['content']['text'];
			}
		}

		return implode('', $parts);
	}

	/**
	 * @param list<array<string, mixed>> $nodes
	 *
	 * @return array<int, string>
	 */
	private function batchLoadAssetDefaultAlts(array $nodes, ?int $siteId = null): array
	{
		if (null === $this->entityManager) {
			return [];
		}

		$assetIds = [];
		foreach ($nodes as $node) {
			if ('image' !== strtolower((string) ($node['type'] ?? ''))) {
				continue;
			}
			$content = is_array($node['content'] ?? null) ? $node['content'] : [];
			$source = is_array($content['source'] ?? null) ? $content['source'] : [];
			if (isset($source['assetId']) && is_numeric($source['assetId'])) {
				$id = (int) $source['assetId'];
				if ($id > 0) {
					$assetIds[$id] = $id;
				}
			}
		}

		if ([] === $assetIds) {
			return [];
		}

		$assets = $this->entityManager->getRepository(AbstractDigitalAsset::class)->findBy(['id' => array_values($assetIds)]);
		$map = [];
		foreach ($assets as $asset) {
			$id = $asset->getId();
			if (null === $id) {
				continue;
			}
			if (null !== $siteId && 0 !== (int) $asset->getSiteId() && (int) $asset->getSiteId() !== $siteId) {
				continue;
			}
			$rawAlt = $asset->getDefaultAlt();
			$alt = '';
			if (is_string($rawAlt)) {
				$alt = trim($rawAlt);
			} elseif (null !== $rawAlt) {
				foreach ($rawAlt->getTranslations() as $tr) {
					if ('' !== trim($tr)) {
						$alt = trim($tr);
						break;
					}
				}
			}
			if ('' !== $alt) {
				$map[(int) $id] = $alt;
			}
		}

		return $map;
	}

	/**
	 * @param list<PrePublishCheckViolation> $violations
	 */
	private function analyzeRichTextHtml(string $html, ?string $blockId, int &$lastHeadingLevel, array &$violations): void
	{
		$dom = new \DOMDocument();
		$prev = libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8" ?><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);

		$xpath = new \DOMXPath($dom);

		// Headings inside rich text
		$headings = $xpath->query('//h1|//h2|//h3|//h4|//h5|//h6');
		if (false !== $headings) {
			foreach ($headings as $el) {
				if (!$el instanceof \DOMElement) {
					continue;
				}
				$level = (int) substr(strtolower($el->tagName), 1);
				if ('' === trim($el->textContent)) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_empty_heading',
						severity: PrePublishCheckViolation::SEVERITY_ERROR,
						message: sprintf('Rich-text heading (H%d) is empty.', $level),
						blockId: $blockId,
						criterion: '2.4.6',
					);
				}
				if ($level > $lastHeadingLevel + 1) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_heading_skip',
						severity: PrePublishCheckViolation::SEVERITY_ERROR,
						message: sprintf('Heading level skipped from H%d to H%d inside text block.', $lastHeadingLevel, $level),
						blockId: $blockId,
						criterion: '1.3.1',
					);
				}
				$lastHeadingLevel = $level;
			}
		}

		// Empty links
		$links = $xpath->query('//a');
		if (false !== $links) {
			foreach ($links as $a) {
				if (!$a instanceof \DOMElement) {
					continue;
				}
				$text = trim($a->textContent);
				$aria = trim($a->getAttribute('aria-label').$a->getAttribute('aria-labelledby'));
				$imgAlt = '';
				foreach ($a->getElementsByTagName('img') as $img) {
					$imgAlt .= trim($img->getAttribute('alt'));
				}
				if ('' === $text && '' === $aria && '' === $imgAlt) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_empty_link',
						severity: PrePublishCheckViolation::SEVERITY_ERROR,
						message: 'Link inside text block has no accessible text.',
						blockId: $blockId,
						criterion: '2.4.4',
					);
				}
			}
		}

		// Images missing alt attribute
		$imgs = $xpath->query('//img');
		if (false !== $imgs) {
			foreach ($imgs as $img) {
				if (!$img instanceof \DOMElement) {
					continue;
				}
				if (!$img->hasAttribute('alt')) {
					$violations[] = new PrePublishCheckViolation(
						code: 'wcag_missing_alt',
						severity: PrePublishCheckViolation::SEVERITY_ERROR,
						message: 'Image inside text block is missing an alt attribute.',
						blockId: $blockId,
						criterion: '1.1.1',
					);
				}
			}
		}
	}
}
