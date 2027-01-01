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

	/** @var list<string> */
	private array $allowedDbHosts;

	/**
	 * @param list<string> $allowedRuntimeHosts
	 * @param list<string> $allowedDbHosts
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
		#[Autowire('%control_plane_site_id%')]
		private int $boundSiteId = 0,
		#[Autowire('%control_plane_allowed_db_hosts%')]
		array $allowedDbHosts = [],
	) {
		$this->role = ApplicationRole::fromString($applicationRole);
		$this->allowedRuntimeHosts = self::normalizeHostList($allowedRuntimeHosts);
		$this->allowedDbHosts = self::normalizeHostList($allowedDbHosts);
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

	public function getBoundSiteId(): ?int
	{
		return $this->boundSiteId > 0 ? $this->boundSiteId : null;
	}

	/**
	 * @return list<string>
	 */
	public function getAllowedRuntimeHosts(): array
	{
		return $this->allowedRuntimeHosts;
	}

	/**
	 * @return list<string>
	 */
	public function getAllowedDbHosts(): array
	{
		return $this->allowedDbHosts;
	}

	public function allowsPrivateNetwork(): bool
	{
		return $this->allowPrivateNetwork;
	}

	/**
	 * @param list<string> $hosts
	 *
	 * @return list<string>
	 */
	private static function normalizeHostList(array $hosts): array
	{
		$normalized = [];
		foreach ($hosts as $host) {
			$trimmed = strtolower(trim($host));
			if ('' !== $trimmed) {
				$normalized[] = $trimmed;
			}
		}

		return array_values(array_unique($normalized));
	}
}
