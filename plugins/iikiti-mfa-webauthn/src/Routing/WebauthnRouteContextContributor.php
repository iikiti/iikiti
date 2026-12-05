<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Routing;

use iikiti\CMS\Registry\RouteContextContributorInterface;

final readonly class WebauthnRouteContextContributor implements RouteContextContributorInterface
{
	public function getConsumerProxyRoutes(): array
	{
		return [];
	}

	public function getSiteIndependentRoutes(): array
	{
		return [
			'api_auth_webauthn_login_options',
			'api_auth_webauthn_login_verify',
			'api_auth_webauthn_mfa_options',
			'api_auth_webauthn_credentials_list',
			'api_auth_webauthn_register_options',
			'api_auth_webauthn_register_verify',
			'api_auth_webauthn_credential_rename',
			'api_auth_webauthn_credential_delete',
		];
	}

	public function getApplicationAdminSettingsPathPatterns(): array
	{
		return ['^/api/admin/webauthn/'];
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
		return ['/api/auth/webauthn/'];
	}

	public function getSessionFormPathPrefixes(): array
	{
		return [];
	}
}
