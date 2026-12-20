<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Entity;

use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;

/**
 * Self-hosted web font family and its detected variants/subsets.
 *
 * Persisted in the global partition (`site_id = 0`) so global, SiteGroup, and
 * Site scopes share one STI subtype with deterministic inheritance and zero
 * schema migrations.
 */
#[ORM\Entity(repositoryClass: FontFamilyRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('font_family')]
class FontFamily extends DbObject
{
	public const bool SITE_SPECIFIC = false;

	public const string SCOPE_GLOBAL = 'global';
	public const string SCOPE_SITE_GROUP = 'site_group';
	public const string SCOPE_SITE = 'site';

	public const string SUBSET_UNICODE_RANGE = 'unicode_range';
	public const string SUBSET_PAGE_EXACT = 'page_exact';
	public const string SUBSET_FULL = 'full';

	public const string PROP_SCOPE_TYPE = 'scope_type';
	public const string PROP_SCOPE_ID = 'scope_id';
	public const string PROP_SLUG = 'slug';
	public const string PROP_FAMILY_NAME = 'family_name';
	public const string PROP_CATEGORY = 'category';
	public const string PROP_FALLBACK_STACK = 'fallback_stack';
	public const string PROP_FONT_DISPLAY = 'font_display';
	public const string PROP_SUBSET_MODE = 'subset_mode';
	public const string PROP_ACTIVE = 'active';
	public const string PROP_VARIANTS = 'variants';
	public const string PROP_UPDATED_AT = 'updated_at';

	/** @var list<string> */
	public const array ALLOWED_DISPLAY_MODES = ['swap', 'optional', 'fallback', 'block', 'auto'];

	/** @var list<string> */
	public const array ALLOWED_SUBSET_MODES = [self::SUBSET_UNICODE_RANGE, self::SUBSET_PAGE_EXACT, self::SUBSET_FULL];

	/** @var list<string> */
	public const array ALLOWED_CATEGORIES = ['sans-serif', 'serif', 'monospace', 'display', 'handwriting'];

	/** @var list<string> */
	public const array ALLOWED_STYLES = ['normal', 'italic', 'oblique'];

	public function getScopeType(): string
	{
		$val = $this->getProperties()->get(self::PROP_SCOPE_TYPE)?->getValue();

		return is_string($val) && in_array($val, [self::SCOPE_GLOBAL, self::SCOPE_SITE_GROUP, self::SCOPE_SITE], true) ?
			$val :
			self::SCOPE_GLOBAL;
	}

	public function setScopeType(string $scopeType): static
	{
		$this->setProperty(self::PROP_SCOPE_TYPE, $scopeType);

		return $this;
	}

	public function getScopeId(): int
	{
		$val = $this->getProperties()->get(self::PROP_SCOPE_ID)?->getValue();

		return is_numeric($val) ? (int) $val : 0;
	}

	public function setScopeId(int $scopeId): static
	{
		$this->setProperty(self::PROP_SCOPE_ID, $scopeId);

		return $this;
	}

	public function getSlug(): string
	{
		$val = $this->getProperties()->get(self::PROP_SLUG)?->getValue();

		return is_string($val) ? $val : '';
	}

	public function setSlug(string $slug): static
	{
		$this->setProperty(self::PROP_SLUG, $slug);

		return $this;
	}

	public function getFamilyName(): string
	{
		$val = $this->getProperties()->get(self::PROP_FAMILY_NAME)?->getValue();

		return is_string($val) ? $val : '';
	}

	public function setFamilyName(string $familyName): static
	{
		$this->setProperty(self::PROP_FAMILY_NAME, $familyName);

		return $this;
	}

	public function getCategory(): string
	{
		$val = $this->getProperties()->get(self::PROP_CATEGORY)?->getValue();

		return is_string($val) && in_array($val, self::ALLOWED_CATEGORIES, true) ? $val : 'sans-serif';
	}

	public function setCategory(string $category): static
	{
		$this->setProperty(self::PROP_CATEGORY, in_array($category, self::ALLOWED_CATEGORIES, true) ? $category : 'sans-serif');

		return $this;
	}

	/**
	 * @return list<string>
	 */
	public function getFallbackStack(): array
	{
		$val = $this->getProperties()->get(self::PROP_FALLBACK_STACK)?->getValue();
		if (!is_array($val) || [] === $val) {
			return self::defaultFallbackForCategory($this->getCategory());
		}

		$out = [];
		foreach ($val as $item) {
			if (is_string($item) && '' !== trim($item)) {
				$out[] = trim($item);
			}
		}

		return [] !== $out ? $out : self::defaultFallbackForCategory($this->getCategory());
	}

	/**
	 * @param list<string> $stack
	 */
	public function setFallbackStack(array $stack): static
	{
		$this->setProperty(self::PROP_FALLBACK_STACK, $stack);

		return $this;
	}

	public function getFontDisplay(): string
	{
		$val = $this->getProperties()->get(self::PROP_FONT_DISPLAY)?->getValue();

		return is_string($val) && in_array($val, self::ALLOWED_DISPLAY_MODES, true) ? $val : 'swap';
	}

	public function setFontDisplay(string $display): static
	{
		$this->setProperty(self::PROP_FONT_DISPLAY, in_array($display, self::ALLOWED_DISPLAY_MODES, true) ? $display : 'swap');

		return $this;
	}

	public function getSubsetMode(): string
	{
		$val = $this->getProperties()->get(self::PROP_SUBSET_MODE)?->getValue();

		return is_string($val) && in_array($val, self::ALLOWED_SUBSET_MODES, true) ? $val : self::SUBSET_UNICODE_RANGE;
	}

	public function setSubsetMode(string $mode): static
	{
		$this->setProperty(self::PROP_SUBSET_MODE, in_array($mode, self::ALLOWED_SUBSET_MODES, true) ? $mode : self::SUBSET_UNICODE_RANGE);

		return $this;
	}

	public function isActive(): bool
	{
		$val = $this->getProperties()->get(self::PROP_ACTIVE)?->getValue();

		return null === $val ? true : (bool) $val;
	}

	public function setActive(bool $active): static
	{
		$this->setProperty(self::PROP_ACTIVE, $active);

		return $this;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function getVariants(): array
	{
		$val = $this->getProperties()->get(self::PROP_VARIANTS)?->getValue();
		if (!is_array($val)) {
			return [];
		}

		$out = [];
		foreach ($val as $entry) {
			if (is_array($entry)) {
				/** @var array<string, mixed> $entry */
				$out[] = $entry;
			}
		}

		return $out;
	}

	/**
	 * @param list<array<string, mixed>> $variants
	 */
	public function setVariants(array $variants): static
	{
		$this->setProperty(self::PROP_VARIANTS, $variants);

		return $this;
	}

	public function getUpdatedAt(): ?string
	{
		$val = $this->getProperties()->get(self::PROP_UPDATED_AT)?->getValue();

		return is_string($val) ? $val : null;
	}

	public function touchUpdatedAt(?\DateTimeImmutable $now = null): static
	{
		$this->setProperty(self::PROP_UPDATED_AT, ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM));

		return $this;
	}

	/**
	 * @return list<string>
	 */
	public static function defaultFallbackForCategory(string $category): array
	{
		return match ($category) {
			'serif' => ['Georgia', 'serif'],
			'monospace' => ['ui-monospace', 'Menlo', 'Consolas', 'monospace'],
			'handwriting' => ['cursive'],
			default => ['ui-sans-serif', 'system-ui', '-apple-system', 'sans-serif'],
		};
	}

	public static function slugify(string $name): string
	{
		$slug = strtolower(trim($name));
		$slug = (string) preg_replace('/[^a-z0-9]+/', '-', $slug);
		$slug = trim($slug, '-');

		return '' !== $slug ? substr($slug, 0, 64) : 'font';
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toApiArray(): array
	{
		$variants = [];
		foreach ($this->getVariants() as $variant) {
			$subsets = [];
			$rawSubsets = is_array($variant['subsets'] ?? null) ? $variant['subsets'] : [];
			foreach ($rawSubsets as $subset) {
				if (!is_array($subset)) {
					continue;
				}
				$subsets[] = [
					'name' => (string) ($subset['name'] ?? ''),
					'unicodeRange' => (string) ($subset['unicodeRange'] ?? ''),
					'bytes' => (int) ($subset['bytes'] ?? 0),
					'glyphCount' => (int) ($subset['glyphCount'] ?? 0),
					'url' => '/plugin-assets/iikiti-fonts/f/'.(string) ($subset['token'] ?? '').'.woff2',
				];
			}
			$pageSubsets = is_array($variant['pageSubsets'] ?? null) ? $variant['pageSubsets'] : [];
			$fullToken = (string) ($variant['fullToken'] ?? '');
			$variants[] = [
				'id' => (string) ($variant['id'] ?? ''),
				'originalFilename' => (string) ($variant['originalFilename'] ?? ''),
				'sourceFormat' => (string) ($variant['sourceFormat'] ?? 'woff2'),
				'postscriptName' => (string) ($variant['postscriptName'] ?? ''),
				'subfamilyName' => (string) ($variant['subfamilyName'] ?? ''),
				'weight' => (string) ($variant['weight'] ?? '400'),
				'style' => (string) ($variant['style'] ?? 'normal'),
				'stretch' => (string) ($variant['stretch'] ?? '100%'),
				'isVariable' => (bool) ($variant['isVariable'] ?? false),
				'axes' => is_array($variant['axes'] ?? null) ? $variant['axes'] : [],
				'fullBytes' => (int) ($variant['fullBytes'] ?? 0),
				'fullUrl' => '' !== $fullToken ? '/plugin-assets/iikiti-fonts/f/'.$fullToken.'.woff2' : null,
				'preload' => (bool) ($variant['preload'] ?? false),
				'subsets' => $subsets,
				'pageSubsetCount' => count($pageSubsets),
			];
		}

		return [
			'id' => (int) ($this->getId() ?? 0),
			'scopeType' => $this->getScopeType(),
			'scopeId' => $this->getScopeId(),
			'slug' => $this->getSlug(),
			'familyName' => $this->getFamilyName(),
			'category' => $this->getCategory(),
			'fallbackStack' => $this->getFallbackStack(),
			'fontDisplay' => $this->getFontDisplay(),
			'subsetMode' => $this->getSubsetMode(),
			'active' => $this->isActive(),
			'variants' => $variants,
			'updatedAt' => $this->getUpdatedAt(),
		];
	}
}
