<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Doctrine;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use iikiti\Extension\Telemetry\Query\QueryPatternBuffer;

final class QueryTelemetryStatement extends AbstractStatementMiddleware
{
	public function __construct(
		Statement $statement,
		private readonly string $sql,
		private readonly QueryTelemetryRuntimeState $state,
		private readonly QueryPatternBuffer $buffer,
	) {
		parent::__construct($statement);
	}

	public function execute(): Result
	{
		if (!$this->state->isActive()) {
			return parent::execute();
		}

		$start = hrtime(true);
		try {
			return parent::execute();
		} finally {
			$durationMs = max(0.0, (hrtime(true) - $start) / 1_000_000.0);
			$isSlow = $durationMs >= $this->state->getSlowMs();
			if ($isSlow || $this->state->shouldSample()) {
				$weight = $isSlow ? 1 : $this->state->getSampleWeight();
				$this->buffer->record($this->sql, $durationMs, $isSlow, $weight, $this->state->getKnownDiscriminators());
			}
		}
	}
}
