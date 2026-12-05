<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\DeliveryTokenRepository;

/**
 * Site-scoped, read-only Headless Delivery API token.
 *
 * Stores only the SHA-256 hash of the raw `dlv_...` token in ObjectProperty
 * metadata so no schema migration is required and secrets are never persisted.
 */
#[ORM\Entity(repositoryClass: DeliveryTokenRepository::class)]
class DeliveryToken extends DbObject
{
	public const bool SITE_SPECIFIC = true;
	public const string TOKEN_PREFIX = 'dlv_';

	public function getTokenHash(): ?string
	{
		$val = $this->getProperties()->get('token_hash')?->getValue();

		return is_string($val) && '' !== $val ? $val : null;
	}

	public function setTokenHash(string $hash): void
	{
		$this->setProperty('token_hash', $hash);
	}

	public function getLabel(): string
	{
		$val = $this->getProperties()->get('label')?->getValue();

		return is_string($val) ? $val : '';
	}

	public function setLabel(string $label): void
	{
		$this->setProperty('label', $label);
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		$val = $this->getProperties()->get('expires_at')?->getValue();
		if (!is_string($val) || '' === $val) {
			return null;
		}
		try {
			return new \DateTimeImmutable($val);
		} catch (\Throwable) {
			return null;
		}
	}

	public function setExpiresAt(?\DateTimeImmutable $expiresAt): void
	{
		$this->setProperty('expires_at', $expiresAt?->format(\DateTimeInterface::ATOM));
	}

	public function getRevokedAt(): ?\DateTimeImmutable
	{
		$val = $this->getProperties()->get('revoked_at')?->getValue();
		if (!is_string($val) || '' === $val) {
			return null;
		}
		try {
			return new \DateTimeImmutable($val);
		} catch (\Throwable) {
			return null;
		}
	}

	public function revoke(): void
	{
		$this->setProperty('revoked_at', (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM));
	}

	public function isRevoked(): bool
	{
		return null !== $this->getRevokedAt();
	}

	public function isExpired(): bool
	{
		$expiresAt = $this->getExpiresAt();

		return null !== $expiresAt && $expiresAt <= new \DateTimeImmutable();
	}

	public function isActive(): bool
	{
		return !$this->isRevoked() && !$this->isExpired();
	}
}
