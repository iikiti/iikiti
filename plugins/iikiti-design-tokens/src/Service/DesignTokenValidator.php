<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Service;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\Object\SiteGroupRepository;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Model\DesignTokenDefaults;

/**
 * Fail-closed validator and normalizer for DesignTokenSet payloads.
 *
 * Rejects any raw CSS injection, out-of-range dimensions, dangling palette
 * references, invalid @font-face descriptors, or private/ungranted/non-WOFF2
 * DAM font assets.
 */
final readonly class DesignTokenValidator
{
	private const string PALETTE_NAME_PATTERN = '/^[a-z][a-z0-9-]{0,31}$/D';
	private const string SWATCH_KEY_PATTERN = '/^(?:50|[1-9]00|950)$/D';
	private const string HEX_COLOR_PATTERN = '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D';
	private const string PALETTE_REF_PATTERN = '/^\{palette\.([a-z][a-z0-9-]{0,31})\.(50|[1-9]00|950)\}$/D';
	private const string FONT_FAMILY_PATTERN = '/^[A-Za-z0-9 _-]{1,64}$/D';
	private const string REM_UNIT_PATTERN = '/^(?:0|(?:[0-9]+(?:\.[0-9]{1,4})?)rem)$/D';
	private const string RADIUS_UNIT_PATTERN = '/^(?:0|(?:[0-9]+(?:\.[0-9]{1,4})?)rem|(?:[0-9]{1,4})px)$/D';
	private const string WEIGHT_PATTERN = '/^(?:[1-9]00)(?: [1-9]00)?$/D';

	private const array GENERIC_FONT_FAMILIES = ['sans-serif', 'serif', 'monospace', 'system-ui', 'ui-sans-serif', 'ui-serif', 'ui-monospace'];
	private const array ALLOWED_FONT_STYLES = ['normal', 'italic', 'oblique'];
	private const array ALLOWED_FONT_DISPLAYS = ['swap', 'optional', 'fallback', 'block', 'auto'];

	private const int MAX_CUSTOM_PALETTES = 9;
	private const int MAX_FONT_FACES = 16;

	public function __construct(
		private ?DigitalAssetRepository $assets = null,
		private ?AssetStorageInterface $assetStorage = null,
		private ?SiteGroupRepository $siteGroups = null,
	) {
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array{
	 *     name: string,
	 *     priority: int,
	 *     active: bool,
	 *     enforceWcagAa: bool,
	 *     tokens: array<string, mixed>,
	 *     fontFaces: list<array<string, mixed>>
	 * }
	 */
	public function validatePayload(
		array $input,
		string $scopeType,
		?Site $targetSite = null,
		?SiteGroup $targetGroup = null,
		bool $allowCrossSiteLookup = true,
	): array {
		if (!in_array($scopeType, [DesignTokenSet::SCOPE_SITE, DesignTokenSet::SCOPE_SITE_GROUP], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid scope type "%s".', $scopeType));
		}

		$name = trim((string) ($input['name'] ?? ''));
		if (strlen($name) > 120) {
			throw new \InvalidArgumentException('Token set name must be 120 characters or fewer.');
		}
		$this->assertNoUnsafeCss($name, 'name');

		$priority = (int) ($input['priority'] ?? 100);
		if ($priority < 0 || $priority > 10000) {
			throw new \InvalidArgumentException('Priority must be between 0 and 10000.');
		}

		$active = array_key_exists('active', $input) ? (bool) $input['active'] : true;
		$enforceWcagAa = (bool) ($input['enforceWcagAa'] ?? $input['enforce_wcag_aa'] ?? false);

		$rawTokens = $input['tokens'] ?? [];
		if (!is_array($rawTokens)) {
			throw new \InvalidArgumentException('Tokens payload must be an object.');
		}
		$tokens = $this->validateTokens($rawTokens);

		$rawFonts = $input['fontFaces'] ?? $input['font_faces'] ?? [];
		if (!is_array($rawFonts)) {
			throw new \InvalidArgumentException('fontFaces must be a list.');
		}
		$fontFaces = $this->validateFontFaces($rawFonts, $scopeType, $targetSite, $targetGroup, $allowCrossSiteLookup);

		return [
			'name' => $name,
			'priority' => $priority,
			'active' => $active,
			'enforceWcagAa' => $enforceWcagAa,
			'tokens' => $tokens,
			'fontFaces' => $fontFaces,
		];
	}

	/**
	 * @param array<string, mixed> $rawTokens
	 *
	 * @return array<string, mixed>
	 */
	public function validateTokens(array $rawTokens): array
	{
		$allowedSections = ['palettes', 'semantic', 'typography', 'spacing', 'radii'];
		foreach (array_keys($rawTokens) as $key) {
			if (!in_array((string) $key, $allowedSections, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown token section "%s".', (string) $key));
			}
		}

		$out = [];
		if (isset($rawTokens['palettes']) && is_array($rawTokens['palettes'])) {
			$out['palettes'] = $this->validatePalettes($rawTokens['palettes']);
		}
		if (isset($rawTokens['semantic']) && is_array($rawTokens['semantic'])) {
			$out['semantic'] = $this->validateSemantic($rawTokens['semantic']);
		}
		if (isset($rawTokens['typography']) && is_array($rawTokens['typography'])) {
			$out['typography'] = $this->validateTypography($rawTokens['typography']);
		}
		if (isset($rawTokens['spacing']) && is_array($rawTokens['spacing'])) {
			$out['spacing'] = $this->validateSpacing($rawTokens['spacing']);
		}
		if (isset($rawTokens['radii']) && is_array($rawTokens['radii'])) {
			$out['radii'] = $this->validateRadii($rawTokens['radii']);
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $palettes
	 *
	 * @return array<string, array<string, string>>
	 */
	private function validatePalettes(array $palettes): array
	{
		if (count($palettes) > self::MAX_CUSTOM_PALETTES) {
			throw new \InvalidArgumentException(sprintf('At most %d palettes are allowed.', self::MAX_CUSTOM_PALETTES));
		}

		$normalized = [];
		foreach ($palettes as $group => $swatches) {
			$groupName = (string) $group;
			if (1 !== preg_match(self::PALETTE_NAME_PATTERN, $groupName)) {
				throw new \InvalidArgumentException(sprintf('Invalid palette name "%s".', $groupName));
			}
			if (!is_array($swatches)) {
				throw new \InvalidArgumentException(sprintf('Palette "%s" must be a map of swatch steps.', $groupName));
			}

			$cleanSwatches = [];
			foreach ($swatches as $step => $color) {
				$stepKey = (string) $step;
				if (1 !== preg_match(self::SWATCH_KEY_PATTERN, $stepKey)) {
					throw new \InvalidArgumentException(sprintf('Invalid swatch step "%s" in palette "%s".', $stepKey, $groupName));
				}
				if (null === $color || '' === $color) {
					continue;
				}
				if (!is_string($color)) {
					throw new \InvalidArgumentException(sprintf('Palette color "%s.%s" must be a hex string.', $groupName, $stepKey));
				}
				$cleanSwatches[$stepKey] = $this->normalizeHex($color, sprintf('palettes.%s.%s', $groupName, $stepKey));
			}

			if ([] !== $cleanSwatches) {
				$normalized[$groupName] = $cleanSwatches;
			}
		}

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $semantic
	 *
	 * @return array<string, array<string, string>>
	 */
	private function validateSemantic(array $semantic): array
	{
		$out = [];
		foreach ($semantic as $mode => $pairs) {
			$modeKey = (string) $mode;
			if (!in_array($modeKey, ['light', 'dark'], true)) {
				throw new \InvalidArgumentException(sprintf('Invalid semantic mode "%s". Expected "light" or "dark".', $modeKey));
			}
			if (!is_array($pairs)) {
				throw new \InvalidArgumentException(sprintf('Semantic "%s" must be an object.', $modeKey));
			}

			$cleanPairs = [];
			foreach ($pairs as $tokenKey => $val) {
				$key = (string) $tokenKey;
				if (!in_array($key, DesignTokenDefaults::SEMANTIC_KEYS, true)) {
					throw new \InvalidArgumentException(sprintf('Unknown semantic token "%s.%s".', $modeKey, $key));
				}
				if (null === $val || '' === $val) {
					continue;
				}
				if (!is_string($val)) {
					throw new \InvalidArgumentException(sprintf('Semantic token "%s.%s" must be a string.', $modeKey, $key));
				}
				$trimmed = trim($val);
				if (1 === preg_match(self::PALETTE_REF_PATTERN, $trimmed)) {
					$cleanPairs[$key] = $trimmed;
				} else {
					$this->assertNoUnsafeCss($trimmed, sprintf('semantic.%s.%s', $modeKey, $key));
					$cleanPairs[$key] = $this->normalizeHex($trimmed, sprintf('semantic.%s.%s', $modeKey, $key));
				}
			}

			if ([] !== $cleanPairs) {
				$out[$modeKey] = $cleanPairs;
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $typography
	 *
	 * @return array<string, mixed>
	 */
	private function validateTypography(array $typography): array
	{
		$allowed = [
			'font_sans',
			'font_serif',
			'font_mono',
			'base_size_rem',
			'scale_ratio',
			'line_height_body',
			'line_height_heading',
			'reading_width_ch',
			'content_width_rem',
		];

		$out = [];
		foreach ($typography as $key => $val) {
			$k = (string) $key;
			if (!in_array($k, $allowed, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown typography token "%s".', $k));
			}
			if (null === $val || '' === $val) {
				continue;
			}

			if (in_array($k, ['font_sans', 'font_serif', 'font_mono'], true)) {
				$out[$k] = $this->validateFontStack($val, $k);
				continue;
			}

			if (!is_int($val) && !is_float($val) && !is_numeric($val)) {
				throw new \InvalidArgumentException(sprintf('Typography token "%s" must be numeric.', $k));
			}
			$num = (float) $val;
			match ($k) {
				'base_size_rem' => $this->assertRange($num, 0.75, 1.5, $k),
				'scale_ratio' => $this->assertRange($num, 1.125, 1.5, $k),
				'line_height_body' => $this->assertRange($num, 1.2, 2.0, $k),
				'line_height_heading' => $this->assertRange($num, 1.0, 1.5, $k),
				'reading_width_ch' => $this->assertRange($num, 45.0, 100.0, $k),
				'content_width_rem' => $this->assertRange($num, 40.0, 120.0, $k),
			};
			$out[$k] = 'reading_width_ch' === $k ? (int) round($num) : round($num, 4);
		}

		return $out;
	}

	/**
	 * @return string|list<string>
	 */
	private function validateFontStack(mixed $val, string $field): string|array
	{
		if (is_string($val)) {
			$trimmed = trim($val);
			if (array_key_exists($trimmed, DesignTokenDefaults::FONT_STACK_PRESETS)) {
				return $trimmed;
			}
			$parts = array_values(array_filter(array_map('trim', explode(',', $trimmed)), static fn (string $p): bool => '' !== $p));
			$val = $parts;
		}

		if (!is_array($val) || [] === $val || count($val) > 6) {
			throw new \InvalidArgumentException(sprintf('Typography "%s" must be a preset key or 1-6 font family names.', $field));
		}

		$clean = [];
		$hasGenericFallback = false;
		foreach ($val as $item) {
			if (!is_string($item)) {
				throw new \InvalidArgumentException(sprintf('Font family entry in "%s" must be a string.', $field));
			}
			$fam = trim($item, " \t\n\r\0\x0B\"'");
			$this->assertNoUnsafeCss($fam, $field);
			if (in_array(strtolower($fam), self::GENERIC_FONT_FAMILIES, true)) {
				$hasGenericFallback = true;
			} elseif (1 !== preg_match(self::FONT_FAMILY_PATTERN, $fam)) {
				throw new \InvalidArgumentException(sprintf('Invalid font family name "%s" in "%s".', $fam, $field));
			}
			$clean[] = $fam;
		}
		if (!$hasGenericFallback) {
			throw new \InvalidArgumentException(sprintf('Typography "%s" must include a generic CSS fallback (e.g. sans-serif, serif, monospace).', $field));
		}

		return $clean;
	}

	/**
	 * @param array<string, mixed> $spacing
	 *
	 * @return array<string, string>
	 */
	private function validateSpacing(array $spacing): array
	{
		$out = [];
		foreach ($spacing as $key => $val) {
			$k = (string) $key;
			if (!in_array($k, DesignTokenDefaults::SPACING_KEYS, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown spacing token "%s".', $k));
			}
			if (null === $val || '' === $val) {
				continue;
			}
			if (!is_string($val)) {
				throw new \InvalidArgumentException(sprintf('Spacing token "%s" must be a rem string.', $k));
			}
			$trimmed = trim($val);
			$this->assertNoUnsafeCss($trimmed, 'spacing.'.$k);
			if (1 !== preg_match(self::REM_UNIT_PATTERN, $trimmed)) {
				throw new \InvalidArgumentException(sprintf('Spacing token "%s" must use rem units (e.g. "1rem").', $k));
			}
			$numeric = '0' === $trimmed ? 0.0 : (float) substr($trimmed, 0, -3);
			$this->assertRange($numeric, 0.0, 8.0, 'spacing.'.$k);
			$out[$k] = $trimmed;
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $radii
	 *
	 * @return array<string, string>
	 */
	private function validateRadii(array $radii): array
	{
		$out = [];
		foreach ($radii as $key => $val) {
			$k = (string) $key;
			if (!in_array($k, DesignTokenDefaults::RADII_KEYS, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown radius token "%s".', $k));
			}
			if (null === $val || '' === $val) {
				continue;
			}
			if (!is_string($val)) {
				throw new \InvalidArgumentException(sprintf('Radius token "%s" must be a rem/px string.', $k));
			}
			$trimmed = trim($val);
			$this->assertNoUnsafeCss($trimmed, 'radii.'.$k);
			if (1 !== preg_match(self::RADIUS_UNIT_PATTERN, $trimmed)) {
				throw new \InvalidArgumentException(sprintf('Radius token "%s" must use rem or px units.', $k));
			}
			if (str_ends_with($trimmed, 'rem')) {
				$this->assertRange((float) substr($trimmed, 0, -3), 0.0, 4.0, 'radii.'.$k);
			}
			$out[$k] = $trimmed;
		}

		return $out;
	}

	/**
	 * @param array<mixed> $rawFonts
	 *
	 * @return list<array<string, mixed>>
	 */
	private function validateFontFaces(
		array $rawFonts,
		string $scopeType,
		?Site $targetSite,
		?SiteGroup $targetGroup,
		bool $allowCrossSiteLookup = true,
	): array {
		if (count($rawFonts) > self::MAX_FONT_FACES) {
			throw new \InvalidArgumentException(sprintf('At most %d @font-face declarations are allowed.', self::MAX_FONT_FACES));
		}

		$groupSites = [];
		if (DesignTokenSet::SCOPE_SITE_GROUP === $scopeType && null !== $targetGroup && null !== $this->siteGroups) {
			$groupSites = $this->siteGroups->findSites($targetGroup);
		}

		$clean = [];
		foreach ($rawFonts as $index => $face) {
			if (!is_array($face)) {
				throw new \InvalidArgumentException(sprintf('fontFaces[%d] must be an object.', (int) $index));
			}

			$family = trim((string) ($face['family'] ?? ''));
			$this->assertNoUnsafeCss($family, sprintf('fontFaces[%d].family', (int) $index));
			if (1 !== preg_match(self::FONT_FAMILY_PATTERN, $family)) {
				throw new \InvalidArgumentException(sprintf('Invalid @font-face family "%s".', $family));
			}

			$weight = trim((string) ($face['weight'] ?? '400'));
			if (1 !== preg_match(self::WEIGHT_PATTERN, $weight)) {
				throw new \InvalidArgumentException(sprintf('Invalid @font-face weight "%s". Expected 100-900 or range "100 900".', $weight));
			}

			$style = strtolower(trim((string) ($face['style'] ?? 'normal')));
			if (!in_array($style, self::ALLOWED_FONT_STYLES, true)) {
				throw new \InvalidArgumentException(sprintf('Invalid @font-face style "%s".', $style));
			}

			$display = strtolower(trim((string) ($face['display'] ?? 'swap')));
			if (!in_array($display, self::ALLOWED_FONT_DISPLAYS, true)) {
				throw new \InvalidArgumentException(sprintf('Invalid @font-face display "%s".', $display));
			}

			$assetId = (int) ($face['assetId'] ?? 0);
			if ($assetId <= 0) {
				throw new \InvalidArgumentException(sprintf('fontFaces[%d].assetId must be a positive DAM asset ID.', (int) $index));
			}

			$publicToken = (string) ($face['publicToken'] ?? '');
			if (null !== $this->assets) {
				$asset = $this->resolveAndVerifyWoff2Asset($assetId, $scopeType, $targetSite, $targetGroup, $groupSites, $allowCrossSiteLookup);
				$publicToken = $asset->getPublicToken();
			} elseif (1 !== preg_match('/^[a-f0-9]{64}$/D', $publicToken)) {
				throw new \InvalidArgumentException(sprintf('fontFaces[%d].publicToken must be a 64-hex DAM token.', (int) $index));
			}

			$clean[] = [
				'family' => $family,
				'assetId' => $assetId,
				'publicToken' => $publicToken,
				'weight' => $weight,
				'style' => $style,
				'display' => $display,
			];
		}

		return $clean;
	}

	/**
	 * @param array<Site> $groupSites
	 */
	private function resolveAndVerifyWoff2Asset(
		int $assetId,
		string $scopeType,
		?Site $targetSite,
		?SiteGroup $targetGroup,
		array $groupSites,
		bool $allowCrossSiteLookup,
	): AbstractDigitalAsset {
		if (DesignTokenSet::SCOPE_SITE === $scopeType && null !== $targetSite) {
			$asset = $this->assets?->findAccessibleToSite($assetId, $targetSite);
			if (!$asset instanceof AbstractDigitalAsset) {
				throw new \InvalidArgumentException(sprintf('Font asset #%d does not exist or is not accessible to this site.', $assetId));
			}
		} else {
			if (null === $targetGroup) {
				throw new \InvalidArgumentException('Target SiteGroup is required to validate SiteGroup font assets.');
			}
			if (!$allowCrossSiteLookup) {
				$asset = null !== $targetSite ? $this->assets?->findAccessibleToSite($assetId, $targetSite) : null;
				if (!$asset instanceof AbstractDigitalAsset) {
					throw new \InvalidArgumentException(sprintf('Font asset #%d does not exist or is not accessible to this site.', $assetId));
				}
			} else {
				$asset = $this->assets?->find($assetId);
				if (!$asset instanceof AbstractDigitalAsset) {
					throw new \InvalidArgumentException(sprintf('Font asset #%d does not exist.', $assetId));
				}
				$missingSites = [];
				foreach ($groupSites as $memberSite) {
					if (!$asset->grantsAccessTo($memberSite)) {
						$missingSites[] = (string) ($memberSite->getId() ?? '?');
					}
				}
				if ([] !== $missingSites) {
					throw new \InvalidArgumentException(sprintf('Font asset #%d is not granted to all sites in this SiteGroup (missing site IDs: %s).', $assetId, implode(', ', $missingSites)));
				}
			}
		}

		if (!$asset instanceof UploadedDigitalAsset) {
			throw new \InvalidArgumentException(sprintf('Font asset #%d must be a self-hosted uploaded WOFF2 asset.', $assetId));
		}

		if ($asset->isEffectivelyPrivate()) {
			throw new \InvalidArgumentException(sprintf('Font asset #%d must be public (not private or expired) to be used in public stylesheets.', $assetId));
		}

		if ('font/woff2' !== strtolower(trim((string) $asset->getMimeType()))) {
			throw new \InvalidArgumentException(sprintf('Font asset #%d must have MIME type "font/woff2".', $assetId));
		}

		if (null === $this->assetStorage) {
			throw new \InvalidArgumentException(sprintf('Font asset #%d cannot be verified because asset storage is unavailable.', $assetId));
		}

		$storageKey = $asset->getStorageKey();
		if ('' === $storageKey || !$this->assetStorage->exists($storageKey)) {
			throw new \InvalidArgumentException(sprintf('Font asset #%d storage file is missing and cannot be verified.', $assetId));
		}

		$stream = $this->assetStorage->readStream($storageKey);
		$header = is_resource($stream) ? fread($stream, 4) : false;
		if (is_resource($stream)) {
			fclose($stream);
		}
		if ('wOF2' !== $header) {
			throw new \InvalidArgumentException(sprintf('Font asset #%d failed WOFF2 magic-byte verification.', $assetId));
		}

		return $asset;
	}

	private function normalizeHex(string $value, string $field): string
	{
		$trimmed = trim($value);
		$this->assertNoUnsafeCss($trimmed, $field);
		if (1 !== preg_match(self::HEX_COLOR_PATTERN, $trimmed)) {
			throw new \InvalidArgumentException(sprintf('Invalid hex color "%s" for "%s".', $value, $field));
		}
		$hex = strtolower(ltrim($trimmed, '#'));
		if (3 === strlen($hex)) {
			$hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
		}

		return '#'.$hex;
	}

	private function assertRange(float $value, float $min, float $max, string $field): void
	{
		if ($value < $min || $value > $max) {
			throw new \InvalidArgumentException(sprintf('Token "%s" must be between %s and %s.', $field, (string) $min, (string) $max));
		}
	}

	private function assertNoUnsafeCss(string $value, string $field): void
	{
		if (1 === preg_match('/[;{}]|\/\*|\*\/|@import|url\s*\(|expression\s*\(|javascript:|<\/\s*(?:style|script)/i', $value)) {
			throw new \InvalidArgumentException(sprintf('Unsafe CSS/HTML syntax rejected in "%s".', $field));
		}
	}
}
