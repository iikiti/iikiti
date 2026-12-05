<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point for core and plugins to register external Connected Account
 * providers (OAuth 2.0 + PKCE, API key, or manual resource ID).
 */
#[AutoconfigureTag('iikiti.connected_account.provider')]
interface ConnectedAccountProviderInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	/** @return 'oauth2'|'api_key'|'manual' */
	public function getAuthType(): string;

	/** @return list<string> */
	public function getRequiredScopes(): array;

	public function supportsManualResource(): bool;

	/**
	 * @param array<string,string> $oauthClientConfig
	 */
	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string;

	/**
	 * @param array<string,string> $oauthClientConfig
	 */
	public function exchangeCode(string $code, string $codeVerifier, string $redirectUri, array $oauthClientConfig): ConnectedAccountTokenSet;

	/**
	 * @param array<string,string> $oauthClientConfig
	 */
	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet;

	/**
	 * Lists top-level selectable external resources (e.g., GA4 streams, GTM containers, Constant Contact lists).
	 *
	 * @return list<ExternalResourceDescriptor>
	 */
	public function listResources(ConnectedAccount $account, string $accessToken): array;

	/**
	 * Lists sub-resources for a selected resource (e.g., GTM workspace tags & triggers).
	 *
	 * @return list<ExternalSubResourceDescriptor>
	 */
	public function listSubResources(ConnectedAccount $account, string $accessToken, string $resourceId): array;

	/**
	 * Builds an inert, consent-gated `<head>` tag descriptor when `injectHeadTag` is enabled on a site link.
	 */
	public function buildHeadTagDescriptor(ConnectedAccountSiteLink $link): ?HeadTagDescriptor;
}
