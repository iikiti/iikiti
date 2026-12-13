<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorTeams\Client;

interface TeamsClientAdapterInterface
{
	/** @return list<array{id: string, displayName: string}> */
	public function listJoinedTeams(#[\SensitiveParameter] string $accessToken): array;

	/** @return list<array{id: string, displayName: string}> */
	public function listChannels(#[\SensitiveParameter] string $accessToken, string $teamId): array;

	/**
	 * @param array<string,mixed> $adaptiveCard
	 *
	 * @return array{ok: bool, status: int, error: ?string}
	 */
	public function postChannelMessage(#[\SensitiveParameter] string $accessToken, string $teamId, string $channelId, array $adaptiveCard): array;

	/**
	 * @param array<string,mixed> $adaptiveCard
	 *
	 * @return array{ok: bool, status: int, error: ?string}
	 */
	public function postWebhook(#[\SensitiveParameter] string $webhookUrl, array $adaptiveCard): array;

	/** @return array{ok: bool, status: int, message: string} */
	public function testAuth(#[\SensitiveParameter] string $accessToken): array;
}
