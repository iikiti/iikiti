<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Prevents infinite bi-directional sync echo loops by computing canonical payload
 * hashes and tracking in-flight inbound updates within the current request/message.
 * Implements ResetInterface so state never leaks across Messenger worker messages.
 */
final class ConnectorSyncLoopGuard implements ResetInterface
{
	/** @var array<string, true> */
	private array $suppressedKeys = [];

	/**
	 * @param array<string,mixed> $payload
	 */
	public function computeHash(array $payload): string
	{
		$normalized = $this->normalizeRecursive($payload);

		return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
	}

	public function isUnchanged(?string $previousHash, string $newHash): bool
	{
		return null !== $previousHash && '' !== $previousHash && hash_equals($previousHash, $newHash);
	}

	public function suppressOutbound(int $siteId, string $connectorKey, string $localEntityType, string $localEntityId): void
	{
		$this->suppressedKeys[$this->key($siteId, $connectorKey, $localEntityType, $localEntityId)] = true;
	}

	public function isOutboundSuppressed(int $siteId, string $connectorKey, string $localEntityType, string $localEntityId): bool
	{
		return isset($this->suppressedKeys[$this->key($siteId, $connectorKey, $localEntityType, $localEntityId)]);
	}

	#[\Override]
	public function reset(): void
	{
		$this->suppressedKeys = [];
	}

	private function key(int $siteId, string $connectorKey, string $localEntityType, string $localEntityId): string
	{
		return sprintf('%d:%s:%s:%s', $siteId, $connectorKey, $localEntityType, $localEntityId);
	}

	/**
	 * @param array<int|string,mixed> $data
	 *
	 * @return array<int|string,mixed>
	 */
	private function normalizeRecursive(array $data): array
	{
		if (!array_is_list($data)) {
			ksort($data);
		}
		foreach ($data as $k => $v) {
			if (is_array($v)) {
				$data[$k] = $this->normalizeRecursive($v);
			}
		}

		return $data;
	}
}
