<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSlack\Client;

interface SlackClientAdapterInterface
{
	/**
	 * @return list<array{id: string, name: string}>
	 */
	public function listChannels(#[\SensitiveParameter] string $accessToken): array;

	/**
	 * @param array<string,mixed> $payload
	 *
	 * @return array{ok: bool, status: int, error: ?string}
	 */
	public function postMessage(#[\SensitiveParameter] string $accessToken, string $channelId, array $payload): array;

	/**
	 * @param array<string,mixed> $payload
	 *
	 * @return array{ok: bool, status: int, error: ?string}
	 */
	public function postWebhook(#[\SensitiveParameter] string $webhookUrl, array $payload): array;

	/**
	 * @return array{ok: bool, status: int, message: string}
	 */
	public function testAuth(#[\SensitiveParameter] string $accessToken): array;
}
