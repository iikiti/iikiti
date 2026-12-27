<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Central registry of all tagged `iikiti.config_codec` implementations.
 */
final class ConfigCodecRegistry
{
	/** @var array<string, ConfigCodecInterface> */
	private array $codecs = [];

	/** @param iterable<ConfigCodecInterface> $codecs */
	public function __construct(
		#[AutowireIterator('iikiti.config_codec')]
		iterable $codecs = [],
	) {
		foreach ($codecs as $codec) {
			$this->codecs[$codec->getType()] = $codec;
		}
		ksort($this->codecs);
	}

	public function get(string $type): ?ConfigCodecInterface
	{
		return $this->codecs[$type] ?? null;
	}

	public function require(string $type): ConfigCodecInterface
	{
		return $this->codecs[$type] ?? throw new \InvalidArgumentException(sprintf('Unknown config codec type "%s".', $type));
	}

	public function has(string $type): bool
	{
		return isset($this->codecs[$type]);
	}

	/** @return array<string, ConfigCodecInterface> */
	public function all(): array
	{
		return $this->codecs;
	}

	/** @return array<string, ConfigCodecInterface> */
	public function getGitOpsEligible(): array
	{
		return array_filter(
			$this->codecs,
			static fn (ConfigCodecInterface $codec): bool => $codec->isGitOpsEligible(),
		);
	}

	/** @return list<string> */
	public function types(bool $gitOpsOnly = false): array
	{
		return array_keys($gitOpsOnly ? $this->getGitOpsEligible() : $this->codecs);
	}
}
