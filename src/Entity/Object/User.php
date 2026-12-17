<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use ApiPlatform\Metadata\ApiResource;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Enum\EnumCase;
use iikiti\CMS\Manager\UserRoleManager;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Trait\MfaPreferencesTrait;
use iikiti\CMS\Trait\PreferentialTrait;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Value\TimeZone;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * User entity.
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[ApiResource(graphQlOperations: [])]
class User extends DbObject implements
	PasswordAuthenticatedUserInterface,
	UserInterface
{
	use MfaPreferencesTrait;
	use PreferentialTrait;

	public const bool SITE_SPECIFIC = false;
	public const string PREFERRED_LOCALE_KEY = 'locale';
	public const string ACCOUNT_STATUS_ACTIVE = 'active';
	public const string ACCOUNT_STATUS_DEACTIVATED = 'deactivated';
	public const string ACCOUNT_STATUS_KEY = 'account_status';
	public const string DEACTIVATED_AT_KEY = 'deactivated_at';
	public const string DEACTIVATION_SOURCE_KEY = 'deactivation_source';
	public const string CREDENTIALS_VERSION_KEY = 'credentials_version';
	public const string LAST_LOGIN_AT_KEY = 'last_login_at';

	private ?Site $currentSite = null;

	/**
	 * @return array<string>
	 */
	public function getEmails(): ?array
	{
		return $this->getProperties()->get('emails')?->getValue();
	}

	public function setCurrentSite(Site $site): void
	{
		$this->currentSite = $site;
	}

	public function getCurrentSite(): ?Site
	{
		return $this->currentSite;
	}

	/**
	 * Returns the identifier for this user (e.g. username or email address).
	 *
	 * @return non-empty-string
	 */
	public const TIMEZONE_KEY = 'timezone';

	/**
	 * The user's saved time zone, or null to use the browser's zone. Stored as
	 * the text IANA identifier; returned as a {@see TimeZone} wrapper.
	 */
	public function getTimeZone(): ?TimeZone
	{
		$stored = $this->getPreferences()->get(self::TIMEZONE_KEY);

		return is_string($stored) ? TimeZone::fromNullableString($stored) : null;
	}

	public function getPreferredLocale(): ?LocaleTag
	{
		$locale = $this->getPreferences()->get(self::PREFERRED_LOCALE_KEY);

		return is_string($locale) ? LocaleTag::tryFromString($locale) : null;
	}

	public function setPreferredLocale(LocaleTag|string|null $locale): void
	{
		$tag = is_string($locale) ? LocaleTag::fromString($locale) : $locale;
		$preferences = $this->getPreferences();
		$preferences->set(self::PREFERRED_LOCALE_KEY, $tag?->getTag());
		$this->setPreferences($preferences);
	}

	/**
	 * Saves a time zone, given as a {@see TimeZone} or a text IANA
	 * identifier. Null clears it.
	 *
	 * @throws \InvalidArgumentException when a string is not a known IANA zone
	 */
	public function setTimeZone(TimeZone|string|null $timeZone): void
	{
		$zone = is_string($timeZone) ? TimeZone::fromNullableString($timeZone) : $timeZone;

		$prefs = $this->getPreferences();
		$prefs->set(self::TIMEZONE_KEY, $zone?->getId());
		$this->setPreferences($prefs);
	}

	#[\Override]
	public function getUserIdentifier(): string
	{
		$username = $this->getUsername();
		if (null === $username) {
			throw new UserNotFoundException('No username returned.');
		}

		return $username;
	}

	public function __toString(): string
	{
		return $this->getUserIdentifier();
	}

	/**
	 * @return list<string>
	 */
	#[\Override]
	public function getRoles(): array
	{
		return array_values(UserRoleManager::convertEnumsToStrings($this->getRoleEnums()));
	}

	/**
	 * @return array<string, EnumCase>
	 */
	public function getRoleEnums(): array
	{
		$defaultRoles = UserRoleManager::getDefaultRoles();
		if (null === $this->currentSite) {
			return array_merge($defaultRoles, $this->getGlobalRoles());
		}
		$siteId = $this->currentSite->getId();
		if (null === $siteId) {
			throw new \LogicException('Site ID cannot be null when getting roles.');
		}

		return array_merge($defaultRoles, $this->getRegistrationRoles($siteId));
	}

	#[\Override()]
	public function getPassword(): ?string
	{
		return $this->getProperties()->get('password')?->getValue();
	}

	/**
	 * Returns the identifier for this user (e.g. username or email address).
	 *
	 * @return ?non-empty-string
	 */
	public function getUsername(): ?string
	{
		return $this->getProperties()->get('username')?->getValue();
	}

	public function registeredToSite(string|int|null $siteId): bool
	{
		return !(null === $siteId) && count(
			array_intersect_assoc(
				UserRoleManager::getAllRoles(),
				$this->getRegistrationRoles($siteId)
			)
		) > 0;
	}

	/**
	 * @return array<string,EnumCase>
	 */
	public function getSiteRoles(string|int $siteId): array
	{
		$property = $this->getProperties()->get('roles');

		return UserRoleManager::convertStringsToEnums(
			$property?->getValue()[$siteId] ?? []
		);
	}

	/**
	 * @return array<string,EnumCase>
	 */
	public function getGlobalRoles(): array
	{
		$property = $this->getProperties()->get('roles');

		return UserRoleManager::convertStringsToEnums(
			$property?->getValue()[0] ?? []
		);
	}

	/**
	 * @return array<string,EnumCase>
	 */
	public function getRegistrationRoles(string|int $siteId): array
	{
		return array_merge($this->getGlobalRoles(), $this->getSiteRoles($siteId));
	}

	public function getPreferredTwoFactorProvider(): ?string
	{
		return 'email';
	}

	public function getAccountStatus(): string
	{
		$status = $this->getProperties()->get(self::ACCOUNT_STATUS_KEY)?->getValue();

		return \is_string($status) && '' !== $status ? $status : self::ACCOUNT_STATUS_ACTIVE;
	}

	public function isActive(): bool
	{
		return self::ACCOUNT_STATUS_ACTIVE === $this->getAccountStatus();
	}

	public function setAccountStatus(string $status): void
	{
		if (!\in_array($status, [self::ACCOUNT_STATUS_ACTIVE, self::ACCOUNT_STATUS_DEACTIVATED], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid account status "%s".', $status));
		}

		$this->setScalarProperty(self::ACCOUNT_STATUS_KEY, $status);
	}

	public function getDeactivatedAt(): ?\DateTimeImmutable
	{
		$raw = $this->getProperties()->get(self::DEACTIVATED_AT_KEY)?->getValue();
		if (!\is_string($raw) || '' === $raw) {
			return null;
		}

		try {
			return new \DateTimeImmutable($raw);
		} catch (\Throwable) {
			return null;
		}
	}

	public function setDeactivatedAt(?\DateTimeImmutable $deactivatedAt): void
	{
		$this->setScalarProperty(self::DEACTIVATED_AT_KEY, $deactivatedAt?->format(\DateTimeInterface::ATOM));
	}

	public function getDeactivationSource(): ?string
	{
		$source = $this->getProperties()->get(self::DEACTIVATION_SOURCE_KEY)?->getValue();

		return \is_string($source) && '' !== $source ? $source : null;
	}

	public function setDeactivationSource(?string $source): void
	{
		$this->setScalarProperty(self::DEACTIVATION_SOURCE_KEY, $source);
	}

	public function getCredentialsVersion(): int
	{
		$version = $this->getProperties()->get(self::CREDENTIALS_VERSION_KEY)?->getValue();

		return is_numeric($version) ? (int) $version : 0;
	}

	public function incrementCredentialsVersion(): int
	{
		$next = $this->getCredentialsVersion() + 1;
		$this->setScalarProperty(self::CREDENTIALS_VERSION_KEY, $next);

		return $next;
	}

	public function getLastLoginAt(): ?\DateTimeImmutable
	{
		$raw = $this->getProperties()->get(self::LAST_LOGIN_AT_KEY)?->getValue();
		if (!\is_string($raw) || '' === $raw) {
			return null;
		}

		try {
			return new \DateTimeImmutable($raw);
		} catch (\Throwable) {
			return null;
		}
	}

	public function setLastLoginAt(?\DateTimeImmutable $lastLoginAt): void
	{
		$normalized = $lastLoginAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
		$this->setScalarProperty(self::LAST_LOGIN_AT_KEY, $normalized);
	}

	private function setScalarProperty(string $name, mixed $value): void
	{
		$prop = $this->getProperties()->get($name);
		if (!$prop instanceof ObjectProperty) {
			$prop = new ObjectProperty();
			$prop->setName($name);
			$prop->setObject($this);
			$this->getProperties()->set($name, $prop);
		}

		$prop->setValue($value);
	}
}
