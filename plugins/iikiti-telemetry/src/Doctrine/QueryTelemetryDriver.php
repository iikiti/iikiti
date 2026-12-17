<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use iikiti\Extension\Telemetry\Query\QueryPatternBuffer;

final class QueryTelemetryDriver extends AbstractDriverMiddleware
{
	public function __construct(
		Driver $driver,
		private readonly QueryTelemetryRuntimeState $state,
		private readonly QueryPatternBuffer $buffer,
	) {
		parent::__construct($driver);
	}

	/**
	 * @param array<string,mixed> $params
	 */
	public function connect(#[\SensitiveParameter] array $params): Connection
	{
		return new QueryTelemetryConnection(parent::connect($params), $this->state, $this->buffer);
	}
}
