<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Mode;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * Evaluates global and per-site maintenance & read-only policies independently.
 *
 * A request must be allowed by BOTH the global policy and the site policy:
 * a site-level allowlist or ROLE_SITE_MANAGER bypass can never override an active
 * global maintenance or global read-only freeze.
 */
final readonly class MaintenanceModeResolver
{
	/** @var list<string> */
	private const SAFE_HTTP_METHODS = ['GET', 'HEAD', 'OPTIONS'];

	/** @var list<string> */
	private const ALWAYS_EXEMPT_EXACT_PATHS = [
		'/healthz',
		'/readyz',
		'/login',
		'/logout',
		'/mfa',
		'/admin',
		'/api/internal/response-headers/resolve',
		'/api/internal/firewall/resolve',
	];

	/** @var list<string> */
	private const ALWAYS_EXEMPT_PATH_PREFIXES = [
		'/mfa/',
		'/api/auth/',
		'/api/admin/ops/maintenance',
		'/admin/',
		'/build/',
	];

	public function __construct(
		private MaintenanceStateStore $store,
		private Security $security,
		private SiteAccessPolicy $siteAccessPolicy,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
		private ?ProfilerTimer $timer = null,
	) {
	}

	public function evaluate(Request $request): MaintenanceDecision
	{
		$run = fn (): MaintenanceDecision => $this->doEvaluate($request);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.maintenance.resolve', $run, 'iikiti.request') :
			$run();
	}

	public function isAlwaysExemptPath(string $path): bool
	{
		if (in_array($path, self::ALWAYS_EXEMPT_EXACT_PATHS, true)) {
			return true;
		}

		foreach (self::ALWAYS_EXEMPT_PATH_PREFIXES as $prefix) {
			if (str_starts_with($path, $prefix)) {
				return true;
			}
		}

		if ('dev' === $this->environment && (
			'/_profiler' === $path ||
			str_starts_with($path, '/_profiler/') ||
			'/_wdt' === $path ||
			str_starts_with($path, '/_wdt/')
		)) {
			return true;
		}

		return false;
	}

	private function doEvaluate(Request $request): MaintenanceDecision
	{
		$path = $request->getPathInfo();
		if ($this->isAlwaysExemptPath($path)) {
			return MaintenanceDecision::allow(bypassReason: 'exempt_path');
		}

		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$globalPolicy = $this->store->getGlobalPolicy($site);
		$sitePolicy = null !== $site ? $this->store->getSitePolicy($site) : MaintenancePolicy::normal();

		$globalDecision = $this->evaluateSinglePolicy($request, 'global', $globalPolicy, $globalPolicy, $site);
		$siteDecision = $this->evaluateSinglePolicy($request, 'site', $sitePolicy, $globalPolicy, $site);

		if ($globalDecision->blocked && $siteDecision->blocked) {
			// Both block: return the stricter response (global:maintenance > site:maintenance > global:read_only > site:read_only).
			if (MaintenanceMode::Maintenance === $globalDecision->mode) {
				return $globalDecision;
			}
			if (MaintenanceMode::Maintenance === $siteDecision->mode) {
				return $siteDecision;
			}

			return $globalDecision;
		}

		if ($globalDecision->blocked) {
			return $globalDecision;
		}
		if ($siteDecision->blocked) {
			return $siteDecision;
		}

		return MaintenanceDecision::allow();
	}

	private function evaluateSinglePolicy(
		Request $request,
		string $scope,
		MaintenancePolicy $policy,
		MaintenancePolicy $globalPolicy,
		?Site $site,
	): MaintenanceDecision {
		if (MaintenanceMode::Normal === $policy->mode) {
			return MaintenanceDecision::allow();
		}

		if (MaintenanceMode::ReadOnly === $policy->mode && in_array(strtoupper($request->getMethod()), self::SAFE_HTTP_METHODS, true)) {
			return MaintenanceDecision::allow($policy->mode, $scope, $policy, 'safe_method');
		}

		$clientIp = $request->getClientIp();
		if (\is_string($clientIp) && '' !== $clientIp) {
			$cidrs = 'site' === $scope ?
				array_values(array_unique([...$policy->allowlistedCidrs, ...$globalPolicy->allowlistedCidrs])) :
				$policy->allowlistedCidrs;
			if ([] !== $cidrs && IpUtils::checkIp($clientIp, $cidrs)) {
				return MaintenanceDecision::allow($policy->mode, $scope, $policy, 'ip_allowlist');
			}
		}

		if ($policy->bypassAdmins && $this->isBypassAdmin($scope, $site)) {
			return MaintenanceDecision::allow($policy->mode, $scope, $policy, 'admin_role');
		}

		$siteName = null !== $site ? $site->getProperties()->get('name')?->getValue() : null;
		$siteDomain = null !== $site ? $site->getProperties()->get('domain')?->getValue() : null;
		$siteLabel = (\is_string($siteName) && '' !== trim($siteName)) ? trim($siteName) : ((\is_string($siteDomain) && '' !== trim($siteDomain)) ? trim($siteDomain) : null);
		$brandName = 'site' === $scope && null !== $siteLabel ?
			$siteLabel :
			($siteLabel ?? $this->store->getGlobalBrandName($site));

		return MaintenanceDecision::block($scope, $policy, $site, $brandName);
	}

	private function isBypassAdmin(string $scope, ?Site $site): bool
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return false;
		}

		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}

		if ('site' !== $scope || null === $site) {
			return false;
		}

		return $this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER']);
	}
}
