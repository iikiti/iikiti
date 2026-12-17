<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Exception;

/**
 * Thrown when the Symfony container rebuild fails after a plugin install,
 * update, or activation and an automatic rollback has been executed.
 */
final class PluginContainerRebuildException extends PluginException
{
	/**
	 * @param list<string> $revertedMigrations
	 * @param list<string> $unrevertedMigrations
	 */
	public function __construct(
		public readonly string $slug,
		public readonly string $operation,
		public readonly ?string $rebuildError,
		public readonly bool $rolledBack,
		public readonly bool $recoveryRebuildSucceeded,
		public readonly array $revertedMigrations = [],
		public readonly array $unrevertedMigrations = [],
	) {
		$summary = sprintf(
			'Container rebuild failed during %s of plugin "%s". Changes were automatically rolled back%s.',
			$operation,
			$slug,
			$recoveryRebuildSucceeded ? '' : ' (recovery container rebuild also failed — check logs)',
		);
		parent::__construct($summary);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toResultArray(): array
	{
		return [
			'slug' => $this->slug,
			'operation' => $this->operation,
			'rolledBack' => $this->rolledBack,
			'recoveryRebuildSucceeded' => $this->recoveryRebuildSucceeded,
			'rebuildError' => $this->rebuildError,
			'revertedMigrations' => $this->revertedMigrations,
			'unrevertedMigrations' => $this->unrevertedMigrations,
		];
	}
}
