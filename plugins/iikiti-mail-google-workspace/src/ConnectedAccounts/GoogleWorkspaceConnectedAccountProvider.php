<?php

declare(strict_types=1);

namespace iikiti\Extension\MailGoogleWorkspace\ConnectedAccounts;

use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\ConnectedAccounts\Provider\AbstractGoogleOAuthProvider;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;

final class GoogleWorkspaceConnectedAccountProvider extends AbstractGoogleOAuthProvider
{
	public const string KEY = 'google_workspace';

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Google Workspace (Gmail)';
	}

	public function getRequiredScopes(): array
	{
		return ['https://www.googleapis.com/auth/gmail.send'];
	}

	#[\Override]
	public function supportsManualResource(): bool
	{
		return false;
	}

	public function listResources(ConnectedAccount $account, string $accessToken): array
	{
		return [];
	}

	public function listSubResources(ConnectedAccount $account, string $accessToken, string $resourceId): array
	{
		return [];
	}

	public function buildHeadTagDescriptor(ConnectedAccountSiteLink $link): ?HeadTagDescriptor
	{
		return null;
	}
}
