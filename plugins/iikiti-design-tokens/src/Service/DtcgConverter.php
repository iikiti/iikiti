<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Service;

/**
 * Converts between iikiti's structured token schema and W3C Design Tokens
 * Community Group (DTCG) JSON ($type / $value).
 */
final readonly class DtcgConverter
{
	/**
	 * @param array<string, mixed> $tokens
	 *
	 * @return array<string, mixed>
	 */
	public function export(array $tokens): array
	{
		$dtcg = [];

		if (isset($tokens['palettes']) && is_array($tokens['palettes'])) {
			foreach ($tokens['palettes'] as $group => $swatches) {
				if (!is_array($swatches)) {
					continue;
				}
				foreach ($swatches as $step => $hex) {
					if (is_string($hex)) {
						$dtcg['palette'][(string) $group][(string) $step] = [
							'$type' => 'color',
							'$value' => $hex,
						];
					}
				}
			}
		}

		if (isset($tokens['semantic']) && is_array($tokens['semantic'])) {
			foreach (['light', 'dark'] as $mode) {
				if (!isset($tokens['semantic'][$mode]) || !is_array($tokens['semantic'][$mode])) {
					continue;
				}
				foreach ($tokens['semantic'][$mode] as $key => $val) {
					if (is_string($val)) {
						$dtcg['semantic'][$mode][(string) $key] = [
							'$type' => 'color',
							'$value' => $val,
						];
					}
				}
			}
		}

		if (isset($tokens['typography']) && is_array($tokens['typography'])) {
			foreach ($tokens['typography'] as $key => $val) {
				$type = in_array((string) $key, ['font_sans', 'font_serif', 'font_mono'], true) ? 'fontFamily' : 'number';
				$dtcg['typography'][(string) $key] = [
					'$type' => $type,
					'$value' => $val,
				];
			}
		}

		if (isset($tokens['spacing']) && is_array($tokens['spacing'])) {
			foreach ($tokens['spacing'] as $key => $val) {
				if (is_string($val)) {
					$dtcg['spacing'][(string) $key] = [
						'$type' => 'dimension',
						'$value' => $val,
					];
				}
			}
		}

		if (isset($tokens['radii']) && is_array($tokens['radii'])) {
			foreach ($tokens['radii'] as $key => $val) {
				if (is_string($val)) {
					$dtcg['radii'][(string) $key] = [
						'$type' => 'dimension',
						'$value' => $val,
					];
				}
			}
		}

		return $dtcg;
	}

	/**
	 * @param array<string, mixed> $dtcg
	 *
	 * @return array<string, mixed>
	 */
	public function import(array $dtcg): array
	{
		$tokens = [];

		$paletteNode = $dtcg['palette'] ?? $dtcg['palettes'] ?? null;
		if (is_array($paletteNode)) {
			foreach ($paletteNode as $group => $swatches) {
				if (!is_array($swatches)) {
					continue;
				}
				foreach ($swatches as $step => $entry) {
					$val = $this->unwrapValue($entry);
					if (is_string($val)) {
						$tokens['palettes'][(string) $group][(string) $step] = $val;
					}
				}
			}
		}

		if (isset($dtcg['semantic']) && is_array($dtcg['semantic'])) {
			foreach (['light', 'dark'] as $mode) {
				if (!isset($dtcg['semantic'][$mode]) || !is_array($dtcg['semantic'][$mode])) {
					continue;
				}
				foreach ($dtcg['semantic'][$mode] as $key => $entry) {
					$val = $this->unwrapValue($entry);
					if (is_string($val)) {
						$tokens['semantic'][$mode][(string) $key] = $val;
					}
				}
			}
		}

		foreach (['typography', 'spacing', 'radii'] as $section) {
			if (!isset($dtcg[$section]) || !is_array($dtcg[$section])) {
				continue;
			}
			foreach ($dtcg[$section] as $key => $entry) {
				$val = $this->unwrapValue($entry);
				if (null !== $val) {
					$tokens[$section][(string) $key] = $val;
				}
			}
		}

		if ([] === $tokens) {
			throw new \InvalidArgumentException('No recognized W3C DTCG token groups found (expected palette, semantic, typography, spacing, or radii).');
		}

		return $tokens;
	}

	private function unwrapValue(mixed $entry): mixed
	{
		if (is_array($entry) && array_key_exists('$value', $entry)) {
			return $entry['$value'];
		}

		return is_scalar($entry) ? $entry : null;
	}
}
