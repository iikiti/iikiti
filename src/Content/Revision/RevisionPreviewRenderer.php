<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;

/**
 * Renders a {@see RevisionSnapshot} into self-contained HTML for `<iframe sandbox srcdoc>`
 * visual comparison. Uses a no-cache context so snapshot output never enters
 * {@see \iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache}.
 */
final readonly class RevisionPreviewRenderer
{
	public function __construct(private BlockRenderer $blockRenderer)
	{
	}

	public function render(RevisionSnapshot $snapshot, string $targetType, ?DbObject $target = null): string
	{
		if (null === $snapshot->blocks) {
			return $this->wrapDocument($this->renderSettingsOnly($snapshot->settings));
		}

		$context = new BlockRenderContext(
			editorMode: false,
			canEdit: false,
			object: $target,
			renderCacheTags: null,
		);

		$parts = [];
		foreach ($snapshot->blocks as $region => $nodes) {
			if (!is_array($nodes)) {
				continue;
			}
			/** @var list<array<string,mixed>> $nodeList */
			$nodeList = array_values(array_filter($nodes, 'is_array'));
			$rendered = $this->blockRenderer->renderRegionTree($nodeList, $context);
			$parts[] = sprintf(
				'<section class="iikiti-rev-preview-region" data-region="%s"><header class="iikiti-rev-preview-region__label">%s</header>%s</section>',
				htmlspecialchars($region, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
				htmlspecialchars($region, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
				$rendered,
			);
		}

		if ([] === $parts) {
			$parts[] = '<p class="iikiti-rev-preview-empty">Empty block tree.</p>';
		}

		return $this->wrapDocument(implode("\n", $parts));
	}

	/** @param array<string,mixed> $settings */
	private function renderSettingsOnly(array $settings): string
	{
		if ([] === $settings) {
			return '<p class="iikiti-rev-preview-empty">No settings recorded.</p>';
		}
		$encoded = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		return sprintf('<pre class="iikiti-rev-preview-settings">%s</pre>', htmlspecialchars((string) $encoded, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
	}

	private function wrapDocument(string $body): string
	{
		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'.
			'<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data: https: http:;">'.
			'<style>body{margin:0;padding:16px;font-family:system-ui,-apple-system,sans-serif;line-height:1.5;color:#1e293b;background:#fff}'.
			'.iikiti-rev-preview-region{border:1px dashed #cbd5e1;border-radius:6px;padding:12px;margin-bottom:12px}'.
			'.iikiti-rev-preview-region__label{font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:#64748b;margin-bottom:8px}'.
			'.iikiti-rev-preview-empty{color:#64748b;font-style:italic}.iikiti-rev-preview-settings{font-size:12px;background:#f8fafc;padding:12px;border-radius:6px;overflow:auto}</style>'.
			'</head><body>'.$body.'</body></html>';
	}
}
