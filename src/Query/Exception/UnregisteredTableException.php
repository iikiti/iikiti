<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Exception;

/**
 * Raised when a QueryBuilder references a table not registered in TableRegistry.
 */
final class UnregisteredTableException extends QueryBuilderException
{
	public static function forTable(string $table): self
	{
		return new self(sprintf(
			'Table "%s" is not registered in the query builder table registry. Register it via a TableProviderInterface implementation.',
			$table,
		));
	}

	public static function forUnknownSchema(string $table, string $schema): self
	{
		return new self(sprintf(
			'Table "%s" references disallowed schema "%s".',
			$table,
			$schema,
		));
	}
}
