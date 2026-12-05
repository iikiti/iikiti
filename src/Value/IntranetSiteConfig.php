<?php

declare(strict_types=1);

namespace iikiti\CMS\Value;

use iikiti\CMS\Entity\Object\Site;

/**
 * Typed site-level Intranet configuration stored under `Site::getConfiguration()` (`intranet.*`).
 */
final readonly class IntranetSiteConfig
{
	public const string MODE_PUBLIC = 'public';
	public const string MODE_AUTHENTICATED = 'authenticated';
	public const string MODE_RESTRICTED = 'restricted';

	/** @var list<string> */
	public const array VALID_MODES = [
		self::MODE_PUBLIC,
		self::MODE_AUTHENTICATED,
		self::MODE_RESTRICTED,
	];

	/**
	 * @param list<int> $defaultAllowedGroupIds
	 */
	public function __construct(
		public string $defaultAccessMode = self::MODE_PUBLIC,
		public array $defaultAllowedGroupIds = [],
		public bool $requireLoginRedirect = true,
		public bool $autoRedirectSso = false,
		public ?string $defaultSsoProviderSlug = null,
		public bool $allowLocalLogin = true,
	) {
	}

	public static function fromSite(?Site $site): self
	{
		if (null === $site) {
			return new self();
		}

		$json = $site->getConfiguration()->getJson();
		$raw = \is_array($json) ? ($json['intranet'] ?? null) : null;
		if (!\is_array($raw)) {
			return new self();
		}

		return self::fromArray($raw);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$mode = \is_string($data['defaultAccessMode'] ?? null) ? strtolower(trim($data['defaultAccessMode'])) : self::MODE_PUBLIC;
		if (!\in_array($mode, self::VALID_MODES, true)) {
			$mode = self::MODE_PUBLIC;
		}

		$groupIds = [];
		if (\is_array($data['defaultAllowedGroupIds'] ?? null)) {
			foreach ($data['defaultAllowedGroupIds'] as $id) {
				if (is_numeric($id) && (int) $id > 0) {
					$groupIds[] = (int) $id;
				}
			}
			$groupIds = array_values(array_unique($groupIds));
			sort($groupIds);
		}

		$slug = \is_string($data['defaultSsoProviderSlug'] ?? null) && '' !== trim($data['defaultSsoProviderSlug']) ?
			strtolower(trim($data['defaultSsoProviderSlug'])) :
			null;

		return new self(
			defaultAccessMode: $mode,
			defaultAllowedGroupIds: $groupIds,
			requireLoginRedirect: (bool) ($data['requireLoginRedirect'] ?? true),
			autoRedirectSso: (bool) ($data['autoRedirectSso'] ?? false),
			defaultSsoProviderSlug: $slug,
			allowLocalLogin: (bool) ($data['allowLocalLogin'] ?? true),
		);
	}

	public function isIntranetMode(): bool
	{
		return self::MODE_PUBLIC !== $this->defaultAccessMode;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'defaultAccessMode' => $this->defaultAccessMode,
			'defaultAllowedGroupIds' => $this->defaultAllowedGroupIds,
			'requireLoginRedirect' => $this->requireLoginRedirect,
			'autoRedirectSso' => $this->autoRedirectSso,
			'defaultSsoProviderSlug' => $this->defaultSsoProviderSlug,
			'allowLocalLogin' => $this->allowLocalLogin,
		];
	}
}
