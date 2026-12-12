<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Target;

use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\DesignTokens\Model\DesignTokenDefaults;
use iikiti\Extension\DesignTokens\Model\ResolvedDesignTokens;

/**
 * Emits canonical `--iikiti-dt-*` CSS custom properties and verified
 * same-origin DAM WOFF2 `@font-face` declarations.
 */
final readonly class CanonicalTokenTarget implements DesignTokenTargetInterface
{
	private const array GENERIC_FAMILIES = ['sans-serif', 'serif', 'monospace', 'system-ui', 'ui-sans-serif', 'ui-serif', 'ui-monospace'];

	#[\Override]
	public function getName(): string
	{
		return 'canonical';
	}

	#[\Override]
	public function supportsSite(Site $site): bool
	{
		return true;
	}

	#[\Override]
	public function compile(ResolvedDesignTokens $tokens, Site $site, array $verifiedFontFaces): string
	{
		$css = '';

		foreach ($verifiedFontFaces as $face) {
			$family = (string) preg_replace('/[\r\n"\\\\]/', '', (string) ($face['family'] ?? ''));
			$token = (string) ($face['publicToken'] ?? '');
			$weight = (string) ($face['weight'] ?? '400');
			$style = (string) ($face['style'] ?? 'normal');
			$display = (string) ($face['display'] ?? 'swap');
			if ('' === $family ||
				1 !== preg_match('/^[a-f0-9]{64}$/D', $token) ||
				1 !== preg_match('/^(?:[1-9]00)(?: [1-9]00)?$/D', $weight) ||
				!in_array($style, ['normal', 'italic', 'oblique'], true) ||
				!in_array($display, ['swap', 'optional', 'fallback', 'block', 'auto'], true)
			) {
				continue;
			}
			$css .= sprintf(
				'@font-face{font-family:"%s";src:url("/assets/%s/original") format("woff2");font-weight:%s;font-style:%s;font-display:%s;}',
				$family,
				$token,
				$weight,
				$style,
				$display,
			);
		}

		$data = $tokens->tokens;
		$light = is_array($data['semantic']['light'] ?? null) ? $data['semantic']['light'] : [];
		$dark = is_array($data['semantic']['dark'] ?? null) ? $data['semantic']['dark'] : [];
		$typo = is_array($data['typography'] ?? null) ? $data['typography'] : [];
		$spacing = is_array($data['spacing'] ?? null) ? $data['spacing'] : [];
		$radii = is_array($data['radii'] ?? null) ? $data['radii'] : [];

		$rootDecls = [];
		foreach ($light as $k => $v) {
			if (is_string($v)) {
				$rootDecls[] = sprintf('--iikiti-dt-%s:%s', str_replace('_', '-', (string) $k), $v);
			}
		}

		foreach (['font_sans', 'font_serif', 'font_mono'] as $fontKey) {
			if (isset($typo[$fontKey])) {
				$rootDecls[] = sprintf('--iikiti-dt-%s:%s', str_replace('_', '-', $fontKey), self::formatFontStack($typo[$fontKey]));
			}
		}

		$baseSize = (float) ($typo['base_size_rem'] ?? 1.0);
		$ratio = (float) ($typo['scale_ratio'] ?? 1.25);
		$rootDecls[] = sprintf('--iikiti-dt-font-size-base:%srem', self::num($baseSize));
		$rootDecls[] = sprintf('--iikiti-dt-font-size-sm:%srem', self::num($baseSize / $ratio));
		$rootDecls[] = sprintf('--iikiti-dt-font-size-lg:%srem', self::num($baseSize * $ratio));
		$rootDecls[] = sprintf('--iikiti-dt-font-size-xl:%srem', self::num($baseSize * ($ratio ** 2)));
		$rootDecls[] = sprintf('--iikiti-dt-font-size-2xl:%srem', self::num($baseSize * ($ratio ** 3)));
		$rootDecls[] = sprintf('--iikiti-dt-line-height-body:%s', self::num((float) ($typo['line_height_body'] ?? 1.6)));
		$rootDecls[] = sprintf('--iikiti-dt-line-height-heading:%s', self::num((float) ($typo['line_height_heading'] ?? 1.15)));
		$rootDecls[] = sprintf('--iikiti-dt-reading-width:%dch', (int) ($typo['reading_width_ch'] ?? 74));
		$rootDecls[] = sprintf('--iikiti-dt-content-width:%srem', self::num((float) ($typo['content_width_rem'] ?? 72.0)));

		foreach ($spacing as $k => $v) {
			if (is_string($v)) {
				$rootDecls[] = sprintf('--iikiti-dt-%s:%s', str_replace('_', '-', (string) $k), $v);
			}
		}
		foreach ($radii as $k => $v) {
			if (is_string($v)) {
				$rootDecls[] = sprintf('--iikiti-dt-%s:%s', str_replace('_', '-', (string) $k), $v);
			}
		}

		$rootDecls[] = 'color-scheme:light';
		$css .= ':root{'.implode(';', $rootDecls).';}';

		$darkDecls = [];
		foreach ($dark as $k => $v) {
			if (is_string($v)) {
				$darkDecls[] = sprintf('--iikiti-dt-%s:%s', str_replace('_', '-', (string) $k), $v);
			}
		}
		if ([] !== $darkDecls) {
			$darkDecls[] = 'color-scheme:dark';
			$css .= 'html.dark{'.implode(';', $darkDecls).';}';
		}

		return $css;
	}

	private static function formatFontStack(mixed $value): string
	{
		if (is_string($value) && isset(DesignTokenDefaults::FONT_STACK_PRESETS[$value])) {
			return DesignTokenDefaults::FONT_STACK_PRESETS[$value];
		}

		$list = is_array($value) ? $value : [(string) $value];
		$formatted = [];
		foreach ($list as $fam) {
			$clean = trim((string) $fam, " \t\n\r\0\x0B\"'");
			if ('' === $clean) {
				continue;
			}
			if (in_array(strtolower($clean), self::GENERIC_FAMILIES, true)) {
				$formatted[] = strtolower($clean);
			} else {
				$formatted[] = '"'.(string) preg_replace('/[\r\n"\\\\]/', '', $clean).'"';
			}
		}

		return [] !== $formatted ? implode(', ', $formatted) : DesignTokenDefaults::FONT_STACK_PRESETS['system-sans'];
	}

	private static function num(float $value): string
	{
		return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
	}
}
