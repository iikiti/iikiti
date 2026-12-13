<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorHubSpot\Client;

use GuzzleHttp\Client;
use HubSpot\Client\Crm\Contacts\Model\Filter;
use HubSpot\Client\Crm\Contacts\Model\FilterGroup;
use HubSpot\Client\Crm\Contacts\Model\PublicObjectSearchRequest;
use HubSpot\Client\Crm\Contacts\Model\SimplePublicObjectInput;
use HubSpot\Client\Crm\Contacts\Model\SimplePublicObjectInputForCreate;
use HubSpot\Factory;

final readonly class HubSpotSdkAdapter implements HubSpotClientAdapterInterface
{
	#[\Override]
	public function listDealPipelines(#[\SensitiveParameter] string $accessToken): array
	{
		$client = Factory::createWithAccessToken($accessToken, new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false]));
		$response = $client->crm()->pipelines()->pipelinesApi()->getAll('deals');
		$out = [];
		foreach ($response->getResults() as $pipeline) {
			$out[] = ['id' => (string) $pipeline->getId(), 'label' => (string) $pipeline->getLabel()];
		}

		return $out;
	}

	#[\Override]
	public function upsertContact(#[\SensitiveParameter] string $accessToken, string $email, array $properties, ?string $existingId = null): array
	{
		try {
			$client = Factory::createWithAccessToken($accessToken, new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false]));
			$props = array_merge($properties, ['email' => $email]);
			if (null !== $existingId && '' !== $existingId) {
				$input = new SimplePublicObjectInput(['properties' => $props]);
				$res = $client->crm()->contacts()->basicApi()->update($existingId, $input);

				return ['ok' => true, 'status' => 200, 'id' => (string) $res->getId(), 'error' => null];
			}

			$input = new SimplePublicObjectInputForCreate(['properties' => $props]);
			$res = $client->crm()->contacts()->basicApi()->create($input);

			return ['ok' => true, 'status' => 201, 'id' => (string) $res->getId(), 'error' => null];
		} catch (\Throwable $e) {
			$code = is_int($e->getCode()) && $e->getCode() > 0 ? $e->getCode() : 500;

			return ['ok' => false, 'status' => $code, 'id' => $existingId, 'error' => $e->getMessage()];
		}
	}

	#[\Override]
	public function searchModifiedContacts(#[\SensitiveParameter] string $accessToken, ?\DateTimeImmutable $since): array
	{
		$client = Factory::createWithAccessToken($accessToken, new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false]));
		$request = new PublicObjectSearchRequest(['limit' => 50, 'properties' => ['email', 'firstname', 'lastname', 'company', 'phone', 'lifecyclestage', 'hs_lead_status']]);
		if (null !== $since) {
			$filter = new Filter([
				'property_name' => 'lastmodifieddate',
				'operator' => 'GTE',
				'value' => (string) ($since->getTimestamp() * 1000),
			]);
			$request->setFilterGroups([new FilterGroup(['filters' => [$filter]])]);
		}
		$response = $client->crm()->contacts()->searchApi()->doSearch($request);
		$contacts = [];
		foreach ($response->getResults() as $row) {
			$props = [];
			foreach ((array) $row->getProperties() as $k => $v) {
				if (is_string($k) && is_scalar($v)) {
					$props[$k] = (string) $v;
				}
			}
			$contacts[] = [
				'id' => (string) $row->getId(),
				'email' => $props['email'] ?? null,
				'properties' => $props,
				'updatedAt' => $row->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
			];
		}

		return $contacts;
	}

	#[\Override]
	public function testAuth(#[\SensitiveParameter] string $accessToken): array
	{
		try {
			$this->listDealPipelines($accessToken);

			return ['ok' => true, 'status' => 200, 'message' => 'Connected to HubSpot CRM.'];
		} catch (\Throwable $e) {
			return ['ok' => false, 'status' => 502, 'message' => 'HubSpot connection test failed: '.$e->getMessage()];
		}
	}
}
