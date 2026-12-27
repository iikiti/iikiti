<?php

declare(strict_types=1);

namespace iikiti\CMS\Backup;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Registry of named `BackupDestinationInterface` backends (local, S3, etc.).
 */
final class BackupDestinationRegistry
{
	/** @var array<string, BackupDestinationInterface> */
	private array $destinations = [];

	/** @param iterable<BackupDestinationInterface> $destinations */
	public function __construct(
		#[AutowireIterator('iikiti.backup_destination')]
		iterable $destinations = [],
		#[Autowire('%kernel.project_dir%/var/backups')]
		string $defaultLocalDir = '',
	) {
		foreach ($destinations as $dest) {
			$this->destinations[$dest->getName()] = $dest;
		}
		if (!isset($this->destinations['local']) && '' !== $defaultLocalDir) {
			$this->destinations['local'] = new LocalBackupDestination($defaultLocalDir, 'local');
		}
		ksort($this->destinations);
	}

	public function get(string $name = 'local'): BackupDestinationInterface
	{
		return $this->destinations[$name] ?? throw new \InvalidArgumentException(sprintf('Unknown backup destination "%s".', $name));
	}

	public function has(string $name): bool
	{
		return isset($this->destinations[$name]);
	}

	/** @return list<string> */
	public function names(): array
	{
		return array_keys($this->destinations);
	}
}
