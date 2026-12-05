<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Standalone daily operational rollup for opt-in anonymous telemetry (excluded from Site Transfer).
 */
#[ORM\Entity]
#[ORM\Table(name: 'telemetry_daily_rollups')]
#[ORM\UniqueConstraint(name: 'uq_telemetry_rollup_date_metric', columns: ['bucket_date', 'metric_key'])]
class TelemetryDailyRollup
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'bucket_date', type: Types::DATE_IMMUTABLE)]
	private \DateTimeImmutable $bucketDate;

	#[ORM\Column(name: 'metric_key', type: Types::STRING, length: 64)]
	private string $metricKey;

	#[ORM\Column(name: 'total_count', type: Types::BIGINT)]
	private int $totalCount = 0;

	#[ORM\Column(name: 'b_10ms', type: Types::BIGINT)]
	private int $b10ms = 0;

	#[ORM\Column(name: 'b_50ms', type: Types::BIGINT)]
	private int $b50ms = 0;

	#[ORM\Column(name: 'b_100ms', type: Types::BIGINT)]
	private int $b100ms = 0;

	#[ORM\Column(name: 'b_250ms', type: Types::BIGINT)]
	private int $b250ms = 0;

	#[ORM\Column(name: 'b_500ms', type: Types::BIGINT)]
	private int $b500ms = 0;

	#[ORM\Column(name: 'b_1000ms', type: Types::BIGINT)]
	private int $b1000ms = 0;

	#[ORM\Column(name: 'b_gt_1000ms', type: Types::BIGINT)]
	private int $bGt1000ms = 0;

	public function __construct(\DateTimeImmutable $bucketDate, string $metricKey)
	{
		$this->bucketDate = $bucketDate;
		$this->metricKey = $metricKey;
	}

	public function getId(): ?int
	{
		return $this->id;
	}
}
