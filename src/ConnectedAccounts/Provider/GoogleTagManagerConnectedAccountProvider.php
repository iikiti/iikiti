<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts\Provider;

use iikiti\CMS\ConnectedAccounts\ExternalResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\ExternalSubResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;

final class GoogleTagManagerConnectedAccountProvider extends AbstractGoogleOAuthProvider
{
	public const KEY = 'google_tag_manager';
	private const GTM_API_BASE = 'https://www.googleapis.com/tagmanager/v2';

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Google Tag Manager';
	}

	#[\Override]
	public function getRequiredScopes(): array
	{
		return [
			'https://www.googleapis.com/auth/tagmanager.readonly',
			'https://www.googleapis.com/auth/tagmanager.edit.containers',
		];
	}

	#[\Override]
	public function listResources(ConnectedAccount $account, string $accessToken): array
	{
		$accounts = $this->httpClient->request('GET', self::GTM_API_BASE.'/accounts', [
			'timeout' => 10,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(true);

		$resources = [];
		foreach ((array) ($accounts['account'] ?? []) as $acct) {
			if (!is_array($acct) || !is_string($acct['path'] ?? null)) {
				continue;
			}
			$acctName = is_string($acct['name'] ?? null) ? $acct['name'] : $acct['path'];
			$containers = $this->httpClient->request('GET', self::GTM_API_BASE.'/'.$acct['path'].'/containers', [
				'timeout' => 10,
				'headers' => ['Authorization' => 'Bearer '.$accessToken],
			])->toArray(false);

			foreach ((array) ($containers['container'] ?? []) as $container) {
				if (!is_array($container)) {
					continue;
				}
				$publicId = is_string($container['publicId'] ?? null) ? $container['publicId'] : '';
				if ('' === $publicId) {
					continue;
				}
				$containerName = is_string($container['name'] ?? null) ? $container['name'] : $publicId;
				$resources[] = new ExternalResourceDescriptor(
					resourceType: 'gtm_container',
					resourceId: $publicId,
					label: sprintf('%s — %s (%s)', $acctName, $containerName, $publicId),
					metadata: [
						'accountPath' => $acct['path'],
						'containerPath' => is_string($container['path'] ?? null) ? $container['path'] : '',
						'publicId' => $publicId,
						'name' => $containerName,
					],
					supportsHeadTag: true,
				);
			}
		}

		return $resources;
	}

	#[\Override]
	public function listSubResources(ConnectedAccount $account, string $accessToken, string $resourceId): array
	{
		$containerPath = '';
		foreach ($this->listResources($account, $accessToken) as $res) {
			if ($res->resourceId === $resourceId && is_string($res->metadata['containerPath'] ?? null)) {
				$containerPath = $res->metadata['containerPath'];
				break;
			}
		}
		if ('' === $containerPath) {
			return [];
		}

		$workspaces = $this->httpClient->request('GET', self::GTM_API_BASE.'/'.$containerPath.'/workspaces', [
			'timeout' => 10,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(false);
		$firstWorkspace = is_array($workspaces['workspace'][0] ?? null) ? $workspaces['workspace'][0] : null;
		$workspacePath = is_string($firstWorkspace['path'] ?? null) ? $firstWorkspace['path'] : '';
		if ('' === $workspacePath) {
			return [];
		}

		$subResources = [];
		$tags = $this->httpClient->request('GET', self::GTM_API_BASE.'/'.$workspacePath.'/tags', [
			'timeout' => 10,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(false);
		foreach ((array) ($tags['tag'] ?? []) as $tag) {
			if (!is_array($tag) || !is_string($tag['tagId'] ?? null)) {
				continue;
			}
			$subResources[] = new ExternalSubResourceDescriptor(
				subResourceType: 'gtm_tag',
				subResourceId: $tag['tagId'],
				label: is_string($tag['name'] ?? null) ? $tag['name'] : 'Tag '.$tag['tagId'],
				metadata: ['type' => $tag['type'] ?? null],
			);
		}

		$triggers = $this->httpClient->request('GET', self::GTM_API_BASE.'/'.$workspacePath.'/triggers', [
			'timeout' => 10,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(false);
		foreach ((array) ($triggers['trigger'] ?? []) as $trigger) {
			if (!is_array($trigger) || !is_string($trigger['triggerId'] ?? null)) {
				continue;
			}
			$subResources[] = new ExternalSubResourceDescriptor(
				subResourceType: 'gtm_trigger',
				subResourceId: $trigger['triggerId'],
				label: is_string($trigger['name'] ?? null) ? $trigger['name'] : 'Trigger '.$trigger['triggerId'],
				metadata: ['type' => $trigger['type'] ?? null],
			);
		}

		return $subResources;
	}

	#[\Override]
	public function buildHeadTagDescriptor(ConnectedAccountSiteLink $link): ?HeadTagDescriptor
	{
		$id = $link->getResourceId();
		if (1 !== preg_match('/^GTM-[A-Z0-9]{4,16}$/', $id)) {
			return null;
		}
		$options = $link->getHeadTagOptions();

		return new HeadTagDescriptor(
			providerKey: self::KEY,
			dedupProvider: 'gtm',
			resourceId: $id,
			scriptUrl: 'https://www.googletagmanager.com/gtm.js',
			parameters: ['containerId' => $id],
			requireConsent: (bool) ($options['requireConsent'] ?? true),
			consentCategory: is_string($options['consentCategory'] ?? null) ? $options['consentCategory'] : 'analytics',
			cspRequirements: [
				'script-src' => ['https://www.googletagmanager.com/gtm.js'],
				'connect-src' => ['https://www.googletagmanager.com', 'https://www.google-analytics.com'],
				'img-src' => ['https://www.googletagmanager.com', 'https://www.google-analytics.com'],
			],
		);
	}

	public function resolveDefaultWorkspacePath(ConnectedAccount $account, string $accessToken, string $publicId): ?string
	{
		$containerPath = '';
		foreach ($this->listResources($account, $accessToken) as $res) {
			if ($res->resourceId === $publicId && is_string($res->metadata['containerPath'] ?? null)) {
				$containerPath = $res->metadata['containerPath'];
				break;
			}
		}
		if ('' === $containerPath) {
			return null;
		}

		$workspaces = $this->httpClient->request('GET', self::GTM_API_BASE.'/'.$containerPath.'/workspaces', [
			'timeout' => 15,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(true);

		$first = is_array($workspaces['workspace'][0] ?? null) ? $workspaces['workspace'][0] : null;
		$path = is_string($first['path'] ?? null) ? $first['path'] : '';

		return '' !== $path ? $path : null;
	}

	/**
	 * @return array{variables: list<array<string, mixed>>, triggers: list<array<string, mixed>>, tags: list<array<string, mixed>>}
	 */
	public function listWorkspaceState(string $accessToken, string $workspacePath): array
	{
		$workspacePath = ltrim($workspacePath, '/');
		$headers = ['Authorization' => 'Bearer '.$accessToken];

		$vars = $this->httpClient->request('GET', self::GTM_API_BASE.'/'.$workspacePath.'/variables', [
			'timeout' => 15,
			'headers' => $headers,
		])->toArray(true);
		$triggers = $this->httpClient->request('GET', self::GTM_API_BASE.'/'.$workspacePath.'/triggers', [
			'timeout' => 15,
			'headers' => $headers,
		])->toArray(true);
		$tags = $this->httpClient->request('GET', self::GTM_API_BASE.'/'.$workspacePath.'/tags', [
			'timeout' => 15,
			'headers' => $headers,
		])->toArray(true);

		return [
			'variables' => array_values(array_filter((array) ($vars['variable'] ?? []), 'is_array')),
			'triggers' => array_values(array_filter((array) ($triggers['trigger'] ?? []), 'is_array')),
			'tags' => array_values(array_filter((array) ($tags['tag'] ?? []), 'is_array')),
		];
	}

	/**
	 * @param array<string, mixed> $variablePayload
	 *
	 * @return array<string, mixed>
	 */
	public function createWorkspaceVariable(string $accessToken, string $workspacePath, array $variablePayload): array
	{
		return $this->httpClient->request('POST', self::GTM_API_BASE.'/'.ltrim($workspacePath, '/').'/variables', [
			'timeout' => 15,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
			'json' => $variablePayload,
		])->toArray(true);
	}

	/**
	 * @param array<string, mixed> $triggerPayload
	 *
	 * @return array<string, mixed>
	 */
	public function createWorkspaceTrigger(string $accessToken, string $workspacePath, array $triggerPayload): array
	{
		return $this->httpClient->request('POST', self::GTM_API_BASE.'/'.ltrim($workspacePath, '/').'/triggers', [
			'timeout' => 15,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
			'json' => $triggerPayload,
		])->toArray(true);
	}

	/**
	 * @param array<string, mixed> $tagPayload
	 *
	 * @return array<string, mixed>
	 */
	public function createWorkspaceTag(string $accessToken, string $workspacePath, array $tagPayload): array
	{
		return $this->httpClient->request('POST', self::GTM_API_BASE.'/'.ltrim($workspacePath, '/').'/tags', [
			'timeout' => 15,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
			'json' => $tagPayload,
		])->toArray(true);
	}
}
