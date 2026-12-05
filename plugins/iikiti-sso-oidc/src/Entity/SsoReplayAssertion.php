<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\SsoOidc\Repository\SsoReplayAssertionRepository;

#[ORM\Entity(repositoryClass: SsoReplayAssertionRepository::class)]
#[ORM\Table(name: 'sso_replay_assertions')]
#[ORM\Index(name: 'idx_sso_replay_expires_at', columns: ['expires_at'])]
class SsoReplayAssertion
{
	#[ORM\Id]
	#[ORM\Column(name: 'assertion_hash', type: Types::STRING, length: 64)]
	private string $assertionHash;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	public function __construct(string $assertionHash, \DateTimeImmutable $expiresAt)
	{
		$this->assertionHash = $assertionHash;
		$this->expiresAt = $expiresAt;
	}

	public function getAssertionHash(): string
	{
		return $this->assertionHash;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}
}
