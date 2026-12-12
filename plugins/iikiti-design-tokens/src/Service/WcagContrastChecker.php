<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Service;

use iikiti\Extension\DesignTokens\Model\ContrastReport;

/**
 * WCAG 2.1 contrast ratio calculator for light and dark semantic color pairs.
 */
final readonly class WcagContrastChecker
{
	/**
	 * Pairs evaluated in both light and dark modes:
	 * [foregroundKey, backgroundKey, category ('text' | 'ui')]
	 *
	 * @var list<array{string, string, string}>
	 */
	public const array REQUIRED_PAIRS = [
		['text', 'bg', 'text'],
		['text', 'surface', 'text'],
		['muted', 'bg', 'text'],
		['muted', 'surface', 'text'],
		['accent', 'bg', 'text'],
		['accent', 'surface', 'text'],
		['on_accent', 'accent', 'text'],
		['on_accent', 'accent_hover', 'text'],
		['danger', 'bg', 'text'],
		['danger', 'surface', 'text'],
		['success', 'bg', 'text'],
		['success', 'surface', 'text'],
		['warning', 'bg', 'text'],
		['warning', 'surface', 'text'],
		['border', 'bg', 'ui'],
		['border', 'surface', 'ui'],
		['focus', 'bg', 'ui'],
		['focus', 'surface', 'ui'],
	];

	public const float THRESHOLD_TEXT_AA = 4.5;
	public const float THRESHOLD_TEXT_AAA = 7.0;
	public const float THRESHOLD_UI_AA = 3.0;
	public const float THRESHOLD_UI_AAA = 4.5;

	/**
	 * @param array<string, mixed> $resolvedTokens
	 */
	public function evaluate(array $resolvedTokens): ContrastReport
	{
		$semantic = is_array($resolvedTokens['semantic'] ?? null) ? $resolvedTokens['semantic'] : [];
		$pairs = [];
		$failures = [];
		$allAa = true;
		$allAaa = true;

		foreach (['light', 'dark'] as $mode) {
			$palette = is_array($semantic[$mode] ?? null) ? $semantic[$mode] : [];
			foreach (self::REQUIRED_PAIRS as [$fgKey, $bgKey, $category]) {
				$fg = is_string($palette[$fgKey] ?? null) ? $palette[$fgKey] : '';
				$bg = is_string($palette[$bgKey] ?? null) ? $palette[$bgKey] : '';
				if ('' === $fg || '' === $bg) {
					continue;
				}

				$ratio = self::contrastRatio($fg, $bg);
				$thresholdAa = 'ui' === $category ? self::THRESHOLD_UI_AA : self::THRESHOLD_TEXT_AA;
				$thresholdAaa = 'ui' === $category ? self::THRESHOLD_UI_AAA : self::THRESHOLD_TEXT_AAA;
				$passesAa = $ratio >= $thresholdAa;
				$passesAaa = $ratio >= $thresholdAaa;

				$entry = [
					'mode' => $mode,
					'foregroundKey' => $fgKey,
					'backgroundKey' => $bgKey,
					'foreground' => $fg,
					'background' => $bg,
					'ratio' => round($ratio, 2),
					'thresholdAa' => $thresholdAa,
					'thresholdAaa' => $thresholdAaa,
					'passesAa' => $passesAa,
					'passesAaa' => $passesAaa,
					'category' => $category,
				];
				$pairs[] = $entry;

				if (!$passesAa) {
					$allAa = false;
					$failures[] = $entry;
				}
				if (!$passesAaa) {
					$allAaa = false;
				}
			}
		}

		return new ContrastReport(
			passingAa: $allAa,
			passingAaa: $allAaa,
			pairs: $pairs,
			failures: $failures,
		);
	}

	public static function contrastRatio(string $hexA, string $hexB): float
	{
		$lumA = self::relativeLuminance($hexA);
		$lumB = self::relativeLuminance($hexB);
		$lighter = max($lumA, $lumB);
		$darker = min($lumA, $lumB);

		return ($lighter + 0.05) / ($darker + 0.05);
	}

	public static function relativeLuminance(string $hex): float
	{
		[$r, $g, $b] = self::hexToRgb($hex);

		return 0.2126 * self::linearize($r / 255.0) +
			0.7152 * self::linearize($g / 255.0) +
			0.0722 * self::linearize($b / 255.0);
	}

	/**
	 * @return array{int, int, int}
	 */
	private static function hexToRgb(string $hex): array
	{
		$clean = ltrim(trim($hex), '#');
		if (3 === strlen($clean)) {
			$clean = $clean[0].$clean[0].$clean[1].$clean[1].$clean[2].$clean[2];
		}
		if (1 !== preg_match('/^[0-9a-fA-F]{6}$/', $clean)) {
			throw new \InvalidArgumentException(sprintf('Invalid hex color "%s".', $hex));
		}

		return [
			(int) hexdec(substr($clean, 0, 2)),
			(int) hexdec(substr($clean, 2, 2)),
			(int) hexdec(substr($clean, 4, 2)),
		];
	}

	private static function linearize(float $channel): float
	{
		return $channel <= 0.03928 ?
			$channel / 12.92 :
			(($channel + 0.055) / 1.055) ** 2.4;
	}
}
