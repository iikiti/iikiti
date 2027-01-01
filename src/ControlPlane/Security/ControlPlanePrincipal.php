<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Stateless authenticated principal for Control Plane <-> Remote Site Runtime
 * Ed25519 M2M requests.
 */
final readonly class ControlPlanePrincipal implements UserInterface
{
	public function __construct(
		private string $senderId,
		private string $direction,
		private ?string $runtimeUuid = null,
		private ?string $siteUuid = null,
	) {
	}

	public function getUserIdentifier(): string
	{
		return $this->direction.':'.$this->senderId;
	}

	public function getRoles(): array
	{
		return ['ROLE_CONTROL_PLANE_M2M'];
	}

	public function eraseCredentials(): void
	{
	}

	public function getSenderId(): string
	{
		return $this->senderId;
	}

	public function getDirection(): string
	{
		return $this->direction;
	}

	public function getRuntimeUuid(): ?string
	{
		return $this->runtimeUuid;
	}

	public function getSiteUuid(): ?string
	{
		return $this->siteUuid;
	}
}
