<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Doctrine;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use iikiti\Extension\Telemetry\Query\QueryPatternBuffer;

final class QueryTelemetryConnection extends AbstractConnectionMiddleware
{
	public function __construct(
		Connection $connection,
		private readonly QueryTelemetryRuntimeState $state,
		private readonly QueryPatternBuffer $buffer,
	) {
		parent::__construct($connection);
	}

	public function prepare(string $sql): Statement
	{
		return new QueryTelemetryStatement(parent::prepare($sql), $sql, $this->state, $this->buffer);
	}

	public function query(string $sql): Result
	{
		if (!$this->state->isActive()) {
			return parent::query($sql);
		}

		$start = hrtime(true);
		try {
			return parent::query($sql);
		} finally {
			$this->recordTiming($sql, $start);
		}
	}

	public function exec(string $sql): int|string
	{
		if (!$this->state->isActive()) {
			return parent::exec($sql);
		}

		$start = hrtime(true);
		try {
			return parent::exec($sql);
		} finally {
			$this->recordTiming($sql, $start);
		}
	}

	private function recordTiming(string $sql, int $startNs): void
	{
		$durationMs = max(0.0, (hrtime(true) - $startNs) / 1_000_000.0);
		$isSlow = $durationMs >= $this->state->getSlowMs();
		if (!$isSlow && !$this->state->shouldSample()) {
			return;
		}

		$weight = $isSlow ? 1 : $this->state->getSampleWeight();
		$this->buffer->record($sql, $durationMs, $isSlow, $weight, $this->state->getKnownDiscriminators());
	}
}
