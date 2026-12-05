<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts\Provider;

use iikiti\CMS\ConnectedAccounts\ExternalResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;

final class GoogleAnalyticsConnectedAccountProvider extends AbstractGoogleOAuthProvider
{
	public const KEY = 'google_analytics';
	private const ADMIN_API_BASE = 'https://analyticsadmin.googleapis.com/v1beta';

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Google Analytics 4';
	}

	#[\Override]
	public function getRequiredScopes(): array
	{
		return [
			'https://www.googleapis.com/auth/analytics.readonly',
			'https://www.googleapis.com/auth/analytics.edit',
		];
	}

	#[\Override]
	public function listResources(ConnectedAccount $account, string $accessToken): array
	{
		$summaries = $this->httpClient->request('GET', self::ADMIN_API_BASE.'/accountSummaries', [
			'timeout' => 10,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(true);

		$resources = [];
		foreach ((array) ($summaries['accountSummaries'] ?? []) as $summary) {
			if (!is_array($summary)) {
				continue;
			}
			$accountName = is_string($summary['displayName'] ?? null) ? $summary['displayName'] : 'Account';
			foreach ((array) ($summary['propertySummaries'] ?? []) as $prop) {
				if (!is_array($prop) || !is_string($prop['property'] ?? null)) {
					continue;
				}
				$propertyPath = $prop['property'];
				$propertyName = is_string($prop['displayName'] ?? null) ? $prop['displayName'] : $propertyPath;
				$streams = $this->httpClient->request('GET', self::ADMIN_API_BASE.'/'.$propertyPath.'/dataStreams', [
					'timeout' => 10,
					'headers' => ['Authorization' => 'Bearer '.$accessToken],
				])->toArray(false);

				foreach ((array) ($streams['dataStreams'] ?? []) as $stream) {
					if (!is_array($stream) || 'WEB_DATA_STREAM' !== ($stream['type'] ?? null)) {
						continue;
					}
					$webData = is_array($stream['webStreamData'] ?? null) ? $stream['webStreamData'] : [];
					$measurementId = is_string($webData['measurementId'] ?? null) ? $webData['measurementId'] : '';
					if ('' === $measurementId) {
						continue;
					}
					$streamName = is_string($stream['displayName'] ?? null) ? $stream['displayName'] : $measurementId;
					$resources[] = new ExternalResourceDescriptor(
						resourceType: 'ga4_stream',
						resourceId: $measurementId,
						label: sprintf('%s — %s (%s)', $accountName, $propertyName.' / '.$streamName, $measurementId),
						metadata: [
							'accountName' => $accountName,
							'property' => $propertyPath,
							'propertyName' => $propertyName,
							'streamName' => $streamName,
							'measurementId' => $measurementId,
						],
						supportsHeadTag: true,
					);
				}
			}
		}

		return $resources;
	}

	#[\Override]
	public function listSubResources(ConnectedAccount $account, string $accessToken, string $resourceId): array
	{
		return [];
	}

	#[\Override]
	public function buildHeadTagDescriptor(ConnectedAccountSiteLink $link): ?HeadTagDescriptor
	{
		$id = $link->getResourceId();
		if (1 !== preg_match('/^G-[A-Z0-9]{4,20}$/', $id)) {
			return null;
		}
		$options = $link->getHeadTagOptions();

		return new HeadTagDescriptor(
			providerKey: self::KEY,
			dedupProvider: 'ga4',
			resourceId: $id,
			scriptUrl: 'https://www.googletagmanager.com/gtag/js',
			parameters: ['measurementId' => $id],
			requireConsent: (bool) ($options['requireConsent'] ?? true),
			consentCategory: is_string($options['consentCategory'] ?? null) ? $options['consentCategory'] : 'analytics',
			cspRequirements: [
				'script-src' => ['https://www.googletagmanager.com/gtag/js'],
				'connect-src' => ['https://www.google-analytics.com', 'https://*.google-analytics.com'],
				'img-src' => ['https://www.google-analytics.com', 'https://*.google-analytics.com'],
			],
		);
	}

	/**
	 * @return list<array{name: string, parameterName: string, displayName: string, scope: string}>
	 */
	public function listCustomDimensions(string $accessToken, string $propertyPath): array
	{
		$propertyPath = ltrim($propertyPath, '/');
		$response = $this->httpClient->request('GET', self::ADMIN_API_BASE.'/'.$propertyPath.'/customDimensions', [
			'timeout' => 15,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(true);

		$result = [];
		foreach ((array) ($response['customDimensions'] ?? []) as $item) {
			if (!is_array($item) || !is_string($item['parameterName'] ?? null)) {
				continue;
			}
			$result[] = [
				'name' => is_string($item['name'] ?? null) ? $item['name'] : '',
				'parameterName' => $item['parameterName'],
				'displayName' => is_string($item['displayName'] ?? null) ? $item['displayName'] : $item['parameterName'],
				'scope' => is_string($item['scope'] ?? null) ? $item['scope'] : 'EVENT',
			];
		}

		return $result;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function createCustomDimension(
		string $accessToken,
		string $propertyPath,
		string $parameterName,
		string $displayName,
		string $scope = 'EVENT',
		?string $description = null,
	): array {
		$propertyPath = ltrim($propertyPath, '/');
		$body = [
			'parameterName' => $parameterName,
			'displayName' => mb_substr($displayName, 0, 82),
			'scope' => $scope,
		];
		if (null !== $description && '' !== $description) {
			$body['description'] = mb_substr($description, 0, 150);
		}

		return $this->httpClient->request('POST', self::ADMIN_API_BASE.'/'.$propertyPath.'/customDimensions', [
			'timeout' => 15,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
			'json' => $body,
		])->toArray(true);
	}

	/**
	 * @return list<array{name: string, parameterName: string, displayName: string, scope: string, measurementUnit: string}>
	 */
	public function listCustomMetrics(string $accessToken, string $propertyPath): array
	{
		$propertyPath = ltrim($propertyPath, '/');
		$response = $this->httpClient->request('GET', self::ADMIN_API_BASE.'/'.$propertyPath.'/customMetrics', [
			'timeout' => 15,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(true);

		$result = [];
		foreach ((array) ($response['customMetrics'] ?? []) as $item) {
			if (!is_array($item) || !is_string($item['parameterName'] ?? null)) {
				continue;
			}
			$result[] = [
				'name' => is_string($item['name'] ?? null) ? $item['name'] : '',
				'parameterName' => $item['parameterName'],
				'displayName' => is_string($item['displayName'] ?? null) ? $item['displayName'] : $item['parameterName'],
				'scope' => is_string($item['scope'] ?? null) ? $item['scope'] : 'EVENT',
				'measurementUnit' => is_string($item['measurementUnit'] ?? null) ? $item['measurementUnit'] : 'STANDARD',
			];
		}

		return $result;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function createCustomMetric(
		string $accessToken,
		string $propertyPath,
		string $parameterName,
		string $displayName,
		string $measurementUnit = 'STANDARD',
		?string $description = null,
	): array {
		$propertyPath = ltrim($propertyPath, '/');
		$body = [
			'parameterName' => $parameterName,
			'displayName' => mb_substr($displayName, 0, 82),
			'scope' => 'EVENT',
			'measurementUnit' => $measurementUnit,
		];
		if (null !== $description && '' !== $description) {
			$body['description'] = mb_substr($description, 0, 150);
		}

		return $this->httpClient->request('POST', self::ADMIN_API_BASE.'/'.$propertyPath.'/customMetrics', [
			'timeout' => 15,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
			'json' => $body,
		])->toArray(true);
	}
}
