<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

/**
 * Declares a third-party or first-party consent-gated service/vendor.
 */
final readonly class ServiceDeclaration
{
	/**
	 * @param list<int>    $purposes
	 * @param list<string> $domains
	 * @param list<string> $scriptPatterns
	 * @param list<string> $embedPatterns
	 */
	public function __construct(
		public string $serviceKey,
		public string $name,
		public string $category,
		public ?int $iabVendorId = null,
		public array $purposes = [],
		public array $domains = [],
		public array $scriptPatterns = [],
		public array $embedPatterns = [],
		public ?string $privacyPolicyUrl = null,
	) {
	}
}
