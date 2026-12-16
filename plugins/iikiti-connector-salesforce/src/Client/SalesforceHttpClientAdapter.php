<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSalesforce\Client;

use iikiti\CMS\Connectors\ConnectorWebhookUrlValidator;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class SalesforceHttpClientAdapter implements SalesforceClientAdapterInterface
{
	public const ALLOWED_INSTANCE_HOSTS = ['*.salesforce.com', '*.my.salesforce.com', '*.force.com'];
	private const API_VERSION = 'v61.0';

	public function __construct(
		private HttpClientInterface $httpClient,
		private ConnectorWebhookUrlValidator $urlValidator,
	) {
	}

	#[\Override]
	public function upsertSObject(
		string $instanceUrl,
		#[\SensitiveParameter]
		string $accessToken,
		string $sObject,
		array $fields,
		?string $existingId = null,
	): array {
		$base = rtrim($this->urlValidator->assertValidForHosts($instanceUrl, self::ALLOWED_INSTANCE_HOSTS), '/');
		$safeClient = new NoPrivateNetworkHttpClient($this->httpClient);
		$method = null !== $existingId && '' !== $existingId ? 'PATCH' : 'POST';
		$url = null !== $existingId && '' !== $existingId ?
			sprintf('%s/services/data/%s/sobjects/%s/%s', $base, self::API_VERSION, rawurlencode($sObject), rawurlencode($existingId)) :
			sprintf('%s/services/data/%s/sobjects/%s', $base, self::API_VERSION, rawurlencode($sObject));

		$response = $safeClient->request($method, $url, [
			'timeout' => 10,
			'max_redirects' => 0,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
			'json' => $fields,
		]);
		$status = $response->getStatusCode();
		$ok = $status >= 200 && $status < 300;
		$data = 204 === $status ? [] : $response->toArray(false);
		$id = $existingId ?? (is_string($data['id'] ?? null) ? $data['id'] : null);

		return [
			'ok' => $ok,
			'status' => $status,
			'id' => $id,
			'error' => $ok ? null : sprintf('Salesforce returned HTTP %d.', $status),
		];
	}

	#[\Override]
	public function queryModifiedSObjects(
		string $instanceUrl,
		#[\SensitiveParameter]
		string $accessToken,
		string $sObject,
		?\DateTimeImmutable $since,
	): array {
		$base = rtrim($this->urlValidator->assertValidForHosts($instanceUrl, self::ALLOWED_INSTANCE_HOSTS), '/');
		$allowedObject = in_array($sObject, ['Lead', 'Contact'], true) ? $sObject : 'Lead';
		$selectCols = 'Lead' === $allowedObject ?
			'Id, FirstName, LastName, Email, Phone, Company, Status, SystemModstamp' :
			'Id, FirstName, LastName, Email, Phone, SystemModstamp';
		$soql = sprintf('SELECT %s FROM %s', $selectCols, $allowedObject);
		if (null !== $since) {
			$soql .= sprintf(' WHERE SystemModstamp > %s', $since->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
		}
		$soql .= ' ORDER BY SystemModstamp DESC LIMIT 50';

		$safeClient = new NoPrivateNetworkHttpClient($this->httpClient);
		$data = $safeClient->request('GET', sprintf('%s/services/data/%s/query', $base, self::API_VERSION), [
			'timeout' => 10,
			'max_redirects' => 0,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
			'query' => ['q' => $soql],
		])->toArray(false);

		$rows = [];
		foreach ((array) ($data['records'] ?? []) as $rec) {
			if (!is_array($rec) || !is_string($rec['Id'] ?? null)) {
				continue;
			}
			$fields = [];
			foreach (['FirstName', 'LastName', 'Email', 'Phone', 'Company', 'Status'] as $f) {
				if (is_scalar($rec[$f] ?? null)) {
					$fields[$f] = (string) $rec[$f];
				}
			}
			$rows[] = [
				'id' => $rec['Id'],
				'fields' => $fields,
				'updatedAt' => is_string($rec['SystemModstamp'] ?? null) ? $rec['SystemModstamp'] : null,
			];
		}

		return $rows;
	}

	#[\Override]
	public function testAuth(string $instanceUrl, #[\SensitiveParameter] string $accessToken): array
	{
		$base = rtrim($this->urlValidator->assertValidForHosts($instanceUrl, self::ALLOWED_INSTANCE_HOSTS), '/');
		$safeClient = new NoPrivateNetworkHttpClient($this->httpClient);
		$response = $safeClient->request('GET', sprintf('%s/services/data/%s/limits', $base, self::API_VERSION), [
			'timeout' => 10,
			'max_redirects' => 0,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		]);
		$status = $response->getStatusCode();
		$ok = $status >= 200 && $status < 300;

		return [
			'ok' => $ok,
			'status' => $status,
			'message' => $ok ? 'Connected to Salesforce REST API.' : sprintf('Salesforce auth check failed (HTTP %d).', $status),
		];
	}
}
