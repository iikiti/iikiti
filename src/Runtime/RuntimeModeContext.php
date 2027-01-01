<?php

declare(strict_types=1);

namespace iikiti\CMS\Runtime;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Immutable request/process context exposing the active deployment role and
 * control-plane isolation parameters.
 */
final readonly class RuntimeModeContext
{
	private ApplicationRole $role;

	/** @var list<string> */
	private array $allowedRuntimeHosts;

	/**
	 * @param list<string> $allowedRuntimeHosts
	 */
	public function __construct(
		#[Autowire('%application_role%')]
		string $applicationRole = 'api',
		#[Autowire('%control_plane_site_uuid%')]
		private string $boundSiteUuid = '',
		#[Autowire('%control_plane_allowed_runtime_hosts%')]
		array $allowedRuntimeHosts = [],
		#[Autowire('%control_plane_allow_private_network%')]
		private bool $allowPrivateNetwork = false,
	) {
		$this->role = ApplicationRole::fromString($applicationRole);
		$normalizedHosts = [];
		foreach ($allowedRuntimeHosts as $host) {
			$trimmed = strtolower(trim($host));
			if ('' !== $trimmed) {
				$normalizedHosts[] = $trimmed;
			}
		}
		$this->allowedRuntimeHosts = array_values(array_unique($normalizedHosts));
	}

	public function getRole(): ApplicationRole
	{
		return $this->role;
	}

	public function isControlPlane(): bool
	{
		return ApplicationRole::ControlPlane === $this->role;
	}

	public function isSiteRuntime(): bool
	{
		return ApplicationRole::SiteRuntime === $this->role;
	}

	public function isConsumer(): bool
	{
		return ApplicationRole::Consumer === $this->role;
	}

	public function isMonolithicApi(): bool
	{
		return ApplicationRole::Api === $this->role;
	}

	public function getBoundSiteUuid(): ?string
	{
		$trimmed = trim($this->boundSiteUuid);

		return '' !== $trimmed ? strtolower($trimmed) : null;
	}

	/**
	 * @return list<string>
	 */
	public function getAllowedRuntimeHosts(): array
	{
		return $this->allowedRuntimeHosts;
	}

	public function allowsPrivateNetwork(): bool
	{
		return $this->allowPrivateNetwork;
	}
}
