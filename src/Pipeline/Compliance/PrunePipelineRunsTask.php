<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Compliance;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

final readonly class PrunePipelineRunsTask implements ScheduledTaskProviderInterface
{
	public function __construct(
		private Connection $connection,
	) {
	}

	public function getKey(): string
	{
		return 'core.pipeline.prune_runs';
	}

	public function getName(): string
	{
		return 'Prune Old Pipeline Runs';
	}

	public function getScope(): string
	{
		return 'global';
	}

	public function allowsOverlap(): bool
	{
		return false;
	}

	/** @return array<string, array{type: string, label: string, required?: bool, default?: mixed}> */
	public function getOptionsSchema(): array
	{
		return [
			'retention_days' => [
				'type' => 'integer',
				'label' => 'Retention Days',
				'required' => false,
				'default' => 30,
			],
		];
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return array<string, mixed>
	 */
	public function validateOptions(array $options): array
	{
		$days = max(1, min(365, (int) ($options['retention_days'] ?? 30)));

		return ['retention_days' => $days];
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return array<string, mixed>
	 */
	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return $this->validateOptions($options);
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return iterable<\iikiti\CMS\Batch\BatchMessage>
	 */
	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		$validated = $this->validateOptions($options);
		$cutoff = new \DateTimeImmutable(sprintf('-%d days', (int) $validated['retention_days']))->format(\DateTimeInterface::ATOM);
		$this->connection->executeStatement(
			'DELETE FROM pipeline_runs WHERE created_at < :cutoff',
			['cutoff' => $cutoff],
		);

		return [];
	}
}
