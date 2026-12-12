<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Entity;

use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\DesignTokens\Repository\DesignTokenSetRepository;

/**
 * Design token set scoped to either a Site or a SiteGroup.
 *
 * Persisted in the global partition (site_id = 0) so both Site-scoped and
 * SiteGroup-scoped sets share one STI subtype with zero schema migrations.
 * The structured token payload and DAM font declarations live inside the
 * `settings` ObjectProperty so AssetUsageIndexer tracks font references.
 */
#[ORM\Entity(repositoryClass: DesignTokenSetRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('design_token_set')]
class DesignTokenSet extends DbObject
{
	public const bool SITE_SPECIFIC = false;

	public const string SCOPE_SITE = 'site';
	public const string SCOPE_SITE_GROUP = 'site_group';

	public const string PROP_SCOPE_TYPE = 'scope_type';
	public const string PROP_SCOPE_ID = 'scope_id';
	public const string PROP_NAME = 'name';
	public const string PROP_PRIORITY = 'priority';
	public const string PROP_ACTIVE = 'active';
	public const string PROP_ENFORCE_WCAG_AA = 'enforce_wcag_aa';
	public const string PROP_UPDATED_AT = 'updated_at';
	public const string PROP_SETTINGS = 'settings';

	public function getScopeType(): string
	{
		$val = $this->getProperties()->get(self::PROP_SCOPE_TYPE)?->getValue();

		return is_string($val) ? $val : self::SCOPE_SITE;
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

	public function getName(): string
	{
		$val = $this->getProperties()->get(self::PROP_NAME)?->getValue();

		return is_string($val) ? $val : '';
	}

	public function setName(string $name): static
	{
		$this->setProperty(self::PROP_NAME, $name);

		return $this;
	}

	public function getPriority(): int
	{
		$val = $this->getProperties()->get(self::PROP_PRIORITY)?->getValue();

		return is_numeric($val) ? (int) $val : 100;
	}

	public function setPriority(int $priority): static
	{
		$this->setProperty(self::PROP_PRIORITY, $priority);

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

	public function isEnforceWcagAa(): bool
	{
		return true === $this->getProperties()->get(self::PROP_ENFORCE_WCAG_AA)?->getValue();
	}

	public function setEnforceWcagAa(bool $enforce): static
	{
		$this->setProperty(self::PROP_ENFORCE_WCAG_AA, $enforce);

		return $this;
	}

	public function getUpdatedAt(): string
	{
		$val = $this->getProperties()->get(self::PROP_UPDATED_AT)?->getValue();

		return is_string($val) ? $val : '';
	}

	public function setUpdatedAt(string $isoTimestamp): static
	{
		$this->setProperty(self::PROP_UPDATED_AT, $isoTimestamp);

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getSettingsPayload(): array
	{
		$val = $this->getProperties()->get(self::PROP_SETTINGS)?->getValue();

		return is_array($val) ? $val : [];
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	public function setSettingsPayload(array $settings): static
	{
		$this->setProperty(self::PROP_SETTINGS, $settings);

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getTokens(): array
	{
		$settings = $this->getSettingsPayload();
		$tokens = $settings['tokens'] ?? [];

		return is_array($tokens) ? $tokens : [];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function getFontFaces(): array
	{
		$settings = $this->getSettingsPayload();
		$fonts = $settings['font_faces'] ?? [];

		return is_array($fonts) ? array_values(array_filter($fonts, 'is_array')) : [];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => (int) ($this->getId() ?? 0),
			'scopeType' => $this->getScopeType(),
			'scopeId' => $this->getScopeId(),
			'name' => $this->getName(),
			'priority' => $this->getPriority(),
			'active' => $this->isActive(),
			'enforceWcagAa' => $this->isEnforceWcagAa(),
			'updatedAt' => $this->getUpdatedAt(),
			'tokens' => $this->getTokens(),
			'fontFaces' => $this->getFontFaces(),
		];
	}
}
