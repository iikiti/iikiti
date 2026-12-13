<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSalesforce\Client;

interface SalesforceClientAdapterInterface
{
	/**
	 * @param array<string,string> $fields
	 *
	 * @return array{ok: bool, status: int, id: ?string, error: ?string}
	 */
	public function upsertSObject(
		string $instanceUrl,
		#[\SensitiveParameter]
		string $accessToken,
		string $sObject,
		array $fields,
		?string $existingId = null,
	): array;

	/**
	 * @return list<array{id: string, fields: array<string,string>, updatedAt: ?string}>
	 */
	public function queryModifiedSObjects(
		string $instanceUrl,
		#[\SensitiveParameter]
		string $accessToken,
		string $sObject,
		?\DateTimeImmutable $since,
	): array;

	/** @return array{ok: bool, status: int, message: string} */
	public function testAuth(string $instanceUrl, #[\SensitiveParameter] string $accessToken): array;
}
