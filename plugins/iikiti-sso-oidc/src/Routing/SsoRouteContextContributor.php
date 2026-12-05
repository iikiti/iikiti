<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Routing;

use iikiti\CMS\Registry\RouteContextContributorInterface;

final readonly class SsoRouteContextContributor implements RouteContextContributorInterface
{
	public function getConsumerProxyRoutes(): array
	{
		return [];
	}

	public function getSiteIndependentRoutes(): array
	{
		return [
			'api_auth_sso_login',
			'api_auth_sso_oidc_callback',
			'api_auth_sso_saml_acs',
			'api_auth_sso_saml_metadata',
		];
	}

	public function getApplicationAdminSettingsPathPatterns(): array
	{
		return ['^/api/admin/sso/'];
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
		return ['/api/auth/sso/'];
	}

	public function getSessionFormPathPrefixes(): array
	{
		return [];
	}
}
