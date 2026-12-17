<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use iikiti\Extension\Telemetry\Query\QueryPatternBuffer;

/**
 * Sampled DBAL driver middleware for query pattern telemetry.
 *
 * Injects only pure-PHP services (QueryTelemetryRuntimeState + QueryPatternBuffer)
 * so it never introduces a circular dependency on Doctrine's DBAL Connection.
 */
#[AsMiddleware]
final readonly class QueryTelemetryMiddleware implements Middleware
{
	public function __construct(
		private QueryTelemetryRuntimeState $state,
		private QueryPatternBuffer $buffer,
	) {
	}

	public function wrap(Driver $driver): Driver
	{
		return new QueryTelemetryDriver($driver, $this->state, $this->buffer);
	}
}
