<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\StaticExport;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

final readonly class StaticExportTaskProvider implements ScheduledTaskProviderInterface
{
	public const string KEY = 'site.static_export';
	public const string MESSAGE_TYPE = 'site.static_export';

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getName(): string
	{
		return 'Run static site export';
	}

	public function getScope(): string
	{
		return 'site';
	}

	public function allowsOverlap(): bool
	{
		return false;
	}

	public function getOptionsSchema(): array
	{
		return [
			'targetId' => ['type' => 'integer', 'label' => 'Target ID', 'required' => true],
		];
	}

	public function validateOptions(array $options): array
	{
		$targetId = $options['targetId'] ?? null;
		if (!is_numeric($targetId) || (int) $targetId <= 0) {
			throw new \InvalidArgumentException('targetId must be a positive integer.');
		}

		return ['targetId' => (int) $targetId];
	}

	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return [
			'siteId' => $siteId,
			'targetId' => $options['targetId'] ?? null,
		];
	}

	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		$siteIdInt = is_numeric($siteId) ? (int) $siteId : 0;
		$targetId = is_numeric($options['targetId'] ?? null) ? (int) $options['targetId'] : 0;
		if ($siteIdInt <= 0 || $targetId <= 0) {
			return [];
		}

		return [
			new BatchMessage(
				'export',
				self::MESSAGE_TYPE,
				['siteId' => $siteIdInt, 'targetId' => $targetId],
				sprintf('Static export target #%d (site #%d)', $targetId, $siteIdInt),
				sprintf('static-export:%d:%d:%s', $siteIdInt, $targetId, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d\TH:i')),
			),
		];
	}
}
