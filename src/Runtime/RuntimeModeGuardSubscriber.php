<?php

declare(strict_types=1);

namespace iikiti\CMS\Runtime;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Enforces single-site runtime lock and blocks fleet-level / unmanaged plugin
 * mutations when `APPLICATION_ROLE=site_runtime`.
 *
 * No-op for `api`, `consumer`, and `control_plane` deployments.
 */
final class RuntimeModeGuardSubscriber implements EventSubscriberInterface, ResetInterface
{
	/** @var list<string> */
	private const array ALLOWED_INTERNAL_PREFIXES = [
		'/_cp/runtime/',
		'/_cp/sso/',
		'/healthz',
		'/readyz',
	];

	private ?bool $cachedManagedPlugins = null;
	private bool $singleSiteLockVerified = false;

	public function __construct(
		private readonly RuntimeModeContext $runtimeMode,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	/** @return array<string, array{0: string, 1: int}> */
	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::REQUEST => ['onKernelRequest', 256],
		];
	}

	public function reset(): void
	{
		$this->cachedManagedPlugins = null;
		$this->singleSiteLockVerified = false;
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest() || !$this->runtimeMode->isSiteRuntime()) {
			return;
		}

		$request = $event->getRequest();
		$path = $request->getPathInfo();
		$method = strtoupper($request->getMethod());

		foreach (self::ALLOWED_INTERNAL_PREFIXES as $prefix) {
			if (str_starts_with($path, $prefix)) {
				return;
			}
		}

		if ($this->isForbiddenFleetAccess($method, $path)) {
			throw new AccessDeniedHttpException('This operation is managed by the Control Plane and is disabled on a Site Runtime.');
		}

		if ($this->isManagedPluginMutation($method, $path) && $this->isControlPlaneManagedPlugins()) {
			throw new AccessDeniedHttpException('Plugin lifecycle mutations are managed by the Control Plane for this Site Runtime.');
		}

		$this->assertSingleSiteLock();
	}

	private function isForbiddenFleetAccess(string $method, string $path): bool
	{
		// Block all methods on Control Plane admin API from a Site Runtime.
		if (str_starts_with($path, '/api/admin/control-plane/') || '/api/admin/control-plane' === $path) {
			return true;
		}

		if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
			return false;
		}

		$normalizedPath = rtrim($path, '/');
		$strippedFormat = (string) preg_replace('/\.(?:json|jsonld|xml|yaml|yml)$/i', '', $normalizedPath);

		if ('/api/sites' === $strippedFormat && 'POST' === $method) {
			return true;
		}
		if (in_array($method, ['PUT', 'PATCH', 'DELETE'], true) && 1 === preg_match('#^/api/sites/[^/]+$#', $strippedFormat)) {
			return true;
		}
		if (str_starts_with($path, '/api/admin/settings/application/')) {
			return true;
		}

		return false;
	}

	private function isManagedPluginMutation(string $method, string $path): bool
	{
		if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
			return false;
		}

		if (str_starts_with($path, '/api/admin/plugins/')) {
			return true;
		}

		return 1 === preg_match('#^/api/site/[^/]+/content-optimization/activation(?:/|$)#', $path);
	}

	private function isControlPlaneManagedPlugins(): bool
	{
		if (null !== $this->cachedManagedPlugins) {
			return $this->cachedManagedPlugins;
		}

		try {
			$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
			$mode = $this->connection->fetchOne(sprintf('SELECT plugin_policy_mode FROM %s WHERE id = 1', $linkTable));

			return $this->cachedManagedPlugins = (false === $mode || 'managed' === $mode);
		} catch (\Throwable) {
			// Fail closed when link state cannot be verified.
			return $this->cachedManagedPlugins = true;
		}
	}

	private function assertSingleSiteLock(): void
	{
		if ($this->singleSiteLockVerified) {
			return;
		}

		$boundUuid = $this->runtimeMode->getBoundSiteUuid();
		try {
			$lookupTable = $this->tableNames->resolve('object_lookup');
			$sites = $this->connection->fetchAllAssociative(
				sprintf("SELECT uuid FROM %s WHERE type = 'site' LIMIT 2", $lookupTable),
			);
		} catch (TableNotFoundException) {
			// Allow bootstrap requests before schema/tables are created.
			return;
		} catch (\Throwable) {
			throw new ServiceUnavailableHttpException(null, 'Site Runtime isolation check failed.');
		}

		if (count($sites) > 1) {
			throw new ServiceUnavailableHttpException(null, 'Site Runtime violation: more than one Site exists in this isolated database.');
		}

		$expectedUuid = $boundUuid;
		try {
			$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
			$linkSiteUuid = $this->connection->fetchOne(sprintf('SELECT site_uuid FROM %s WHERE id = 1', $linkTable));
			if (is_string($linkSiteUuid) && '' !== trim($linkSiteUuid)) {
				$normalizedLinkUuid = strtolower(trim($linkSiteUuid));
				if (null !== $expectedUuid && !hash_equals($expectedUuid, $normalizedLinkUuid)) {
					throw new AccessDeniedHttpException('Site Runtime violation: enrolled link site UUID does not match CONTROL_PLANE_SITE_UUID.');
				}
				$expectedUuid = $normalizedLinkUuid;
			}
		} catch (AccessDeniedHttpException $e) {
			throw $e;
		} catch (TableNotFoundException) {
			// Link table may not exist during initial install.
		}

		if (null !== $expectedUuid && 1 === count($sites)) {
			$localUuid = strtolower(trim((string) ($sites[0]['uuid'] ?? '')));
			if ('' === $localUuid || !hash_equals($expectedUuid, $localUuid)) {
				throw new AccessDeniedHttpException('Site Runtime violation: local Site UUID does not match bound site UUID.');
			}
		}

		$this->singleSiteLockVerified = true;
	}
}
