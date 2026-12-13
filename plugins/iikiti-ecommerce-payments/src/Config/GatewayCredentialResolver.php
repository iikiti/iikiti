<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Config;

use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;

/**
 * Unified per-site gateway credential resolver backed by SecretsApi.
 */
final class GatewayCredentialResolver
{
	public function __construct(
		private readonly SiteRepository $siteRepository,
		private readonly SecretsApi $secretsApi,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function resolveApiCredentials(int $siteId, string $gatewayCode): array
	{
		$raw = $this->readSecret($siteId, sprintf('ecommerce_api_secret_%s', $gatewayCode));
		if (is_array($raw)) {
			return $raw;
		}
		if (is_string($raw) && '' !== trim($raw)) {
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				return $decoded;
			}

			return ['secret_key' => $raw];
		}

		return [];
	}

	/**
	 * @return list<string>
	 */
	public function resolveWebhookSecrets(int $siteId, string $gatewayCode): array
	{
		$raw = $this->readSecret($siteId, sprintf('ecommerce_webhook_secret_%s', $gatewayCode));
		if (is_string($raw) && '' !== $raw) {
			return [$raw];
		}
		if (is_array($raw)) {
			$secrets = [];
			foreach ($raw as $item) {
				if (is_string($item) && '' !== $item) {
					$secrets[] = $item;
				}
			}

			return $secrets;
		}

		return [];
	}

	private function readSecret(int $siteId, string $propertyName): mixed
	{
		$site = $this->siteRepository->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (null === $site) {
			return null;
		}

		return $this->secretsApi->get($site, $propertyName);
	}
}
