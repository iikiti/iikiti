<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorHubSpot\Client;

interface HubSpotClientAdapterInterface
{
	/** @return list<array{id: string, label: string}> */
	public function listDealPipelines(#[\SensitiveParameter] string $accessToken): array;

	/**
	 * @param array<string,string> $properties
	 *
	 * @return array{ok: bool, status: int, id: ?string, error: ?string}
	 */
	public function upsertContact(#[\SensitiveParameter] string $accessToken, string $email, array $properties, ?string $existingId = null): array;

	/**
	 * @return list<array{id: string, email: ?string, properties: array<string,string>, updatedAt: ?string}>
	 */
	public function searchModifiedContacts(#[\SensitiveParameter] string $accessToken, ?\DateTimeImmutable $since): array;

	/** @return array{ok: bool, status: int, message: string} */
	public function testAuth(#[\SensitiveParameter] string $accessToken): array;
}
