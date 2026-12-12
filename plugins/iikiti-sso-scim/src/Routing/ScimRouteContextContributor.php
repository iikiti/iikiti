<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Routing;

use iikiti\CMS\Registry\RouteContextContributorInterface;

/**
 * Registers SCIM route context rules and excludes `/api/scim/` from MCP auto-catalog discovery.
 */
final readonly class ScimRouteContextContributor implements RouteContextContributorInterface
{
	public function getConsumerProxyRoutes(): array
	{
		return [];
	}

	public function getSiteIndependentRoutes(): array
	{
		return [];
	}

	public function getApplicationAdminSettingsPathPatterns(): array
	{
		return ['^/api/admin/scim/'];
	}

	public function getSiteScopedSettingsPathPatterns(): array
	{
		return [];
	}

	public function getGuestTokenAllowedPathPrefixes(): array
	{
		return [];
	}

	public function getMcpExcludedPathPrefixes(): array
	{
		return ['/api/scim/'];
	}

	public function getSessionFormPathPrefixes(): array
	{
		return [];
	}
}
