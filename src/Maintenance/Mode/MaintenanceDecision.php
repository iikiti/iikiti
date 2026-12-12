<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Mode;

use iikiti\CMS\Entity\Object\Site;

/**
 * Outcome of evaluating maintenance / read-only mode for an incoming HTTP request.
 */
final readonly class MaintenanceDecision
{
	public function __construct(
		public bool $blocked,
		public MaintenanceMode $mode,
		public string $scope, // 'none' | 'global' | 'site'
		public MaintenancePolicy $policy,
		public ?Site $site = null,
		public ?string $brandName = null,
		public ?string $bypassReason = null,
	) {
	}

	public static function allow(
		MaintenanceMode $mode = MaintenanceMode::Normal,
		string $scope = 'none',
		?MaintenancePolicy $policy = null,
		?string $bypassReason = null,
	): self {
		return new self(
			blocked: false,
			mode: $mode,
			scope: $scope,
			policy: $policy ?? MaintenancePolicy::normal(),
			bypassReason: $bypassReason,
		);
	}

	public static function block(
		string $scope,
		MaintenancePolicy $policy,
		?Site $site = null,
		?string $brandName = null,
	): self {
		return new self(
			blocked: true,
			mode: $policy->mode,
			scope: $scope,
			policy: $policy,
			site: $site,
			brandName: $brandName,
		);
	}
}
