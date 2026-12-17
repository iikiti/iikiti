<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Standalone daily operational rollup for normalized SQL query patterns (excluded from Site Transfer).
 */
#[ORM\Entity]
#[ORM\Table(name: 'telemetry_query_pattern_rollups')]
#[ORM\UniqueConstraint(name: 'uq_tqp_date_hash', columns: ['bucket_date', 'shape_hash'])]
#[ORM\Index(name: 'idx_tqp_table_date', columns: ['primary_table', 'bucket_date'])]
class TelemetryQueryPatternRollup
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'bucket_date', type: Types::DATE_IMMUTABLE)]
	private \DateTimeImmutable $bucketDate;

	#[ORM\Column(name: 'shape_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
	private string $shapeHash;

	#[ORM\Column(name: 'operation', type: Types::STRING, length: 16)]
	private string $operation;

	#[ORM\Column(name: 'primary_table', type: Types::STRING, length: 64)]
	private string $primaryTable;

	/** @var list<string> */
	#[ORM\Column(name: 'tables_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $tables = [];

	/** @var list<array{table:string,column:string,op:string,func?:string}> */
	#[ORM\Column(name: 'where_predicates_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $wherePredicates = [];

	/** @var list<array{left_table:string,left_column:string,right_table:string,right_column:string}> */
	#[ORM\Column(name: 'join_predicates_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $joinPredicates = [];

	/** @var list<array{table:string,column:string,func?:string}> */
	#[ORM\Column(name: 'group_by_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $groupBy = [];

	/** @var list<array{table:string,column:string,dir:string,nulls?:string,func?:string}> */
	#[ORM\Column(name: 'order_by_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $orderBy = [];

	/** @var list<string> */
	#[ORM\Column(name: 'object_types_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $objectTypes = [];

	#[ORM\Column(name: 'total_count', type: Types::BIGINT)]
	private int $totalCount = 0;

	#[ORM\Column(name: 'sampled_count', type: Types::BIGINT)]
	private int $sampledCount = 0;

	#[ORM\Column(name: 'slow_count', type: Types::BIGINT)]
	private int $slowCount = 0;

	#[ORM\Column(name: 'total_duration_ms', type: Types::FLOAT)]
	private float $totalDurationMs = 0.0;

	#[ORM\Column(name: 'max_duration_ms', type: Types::FLOAT)]
	private float $maxDurationMs = 0.0;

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

	public function __construct(
		\DateTimeImmutable $bucketDate,
		string $shapeHash,
		string $operation,
		string $primaryTable,
	) {
		$this->bucketDate = $bucketDate;
		$this->shapeHash = $shapeHash;
		$this->operation = $operation;
		$this->primaryTable = $primaryTable;
	}

	public function getId(): ?int
	{
		return $this->id;
	}
}
