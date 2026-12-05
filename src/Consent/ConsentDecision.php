<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

/**
 * Immutable resolved consent decision for a request/site.
 */
final readonly class ConsentDecision
{
	/**
	 * @param array<string,bool> $categories
	 * @param array<string,bool> $services
	 * @param array<int,bool>    $vendors
	 */
	public function __construct(
		public bool $hasConsented = false,
		public bool $stale = true,
		public array $categories = [ConsentCategory::NECESSARY => true],
		public array $services = [],
		public array $vendors = [],
		public string $legalFramework = 'default',
		public ?string $gppString = null,
		public ?string $tcString = null,
		public ?string $uspString = null,
		public bool $gpcActive = false,
	) {
	}

	public function isCategoryAllowed(string $category): bool
	{
		if (ConsentCategory::NECESSARY === $category) {
			return true;
		}

		if ($this->gpcActive && ConsentCategory::MARKETING === $category) {
			return false;
		}

		if (!$this->hasConsented || $this->stale) {
			return false;
		}

		return true === ($this->categories[$category] ?? false);
	}

	public function isServiceAllowed(string $serviceKey, ?string $fallbackCategory = null): bool
	{
		if (!$this->hasConsented || $this->stale) {
			return ConsentCategory::NECESSARY === $fallbackCategory;
		}

		if (array_key_exists($serviceKey, $this->services)) {
			return true === $this->services[$serviceKey];
		}

		if (null !== $fallbackCategory) {
			return $this->isCategoryAllowed($fallbackCategory);
		}

		return false;
	}
}
