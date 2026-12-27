<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

use iikiti\Extension\Translation\Contract\TranslationConnectorInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class TranslationConnectorRegistry
{
	/** @var array<string, TranslationConnectorInterface> */
	private array $connectors = [];

	/**
	 * @param iterable<TranslationConnectorInterface> $connectors
	 */
	public function __construct(
		#[AutowireIterator('iikiti.translation.connector')]
		iterable $connectors = [],
	) {
		foreach ($connectors as $connector) {
			$this->connectors[$connector->getKey()] = $connector;
		}
	}

	public function get(string $key): ?TranslationConnectorInterface
	{
		return $this->connectors[$key] ?? null;
	}

	/**
	 * @return list<TranslationConnectorInterface>
	 */
	public function all(): array
	{
		return array_values($this->connectors);
	}

	/**
	 * @return list<array{key: string, label: string, supportsAsyncWebhook: bool, supportsGlossarySync: bool}>
	 */
	public function listMetadata(): array
	{
		return array_map(static fn (TranslationConnectorInterface $c): array => [
			'key' => $c->getKey(),
			'label' => $c->getLabel(),
			'supportsAsyncWebhook' => $c->supportsAsyncWebhook(),
			'supportsGlossarySync' => $c->supportsGlossarySync(),
		], array_values($this->connectors));
	}
}
