<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Protocol;

use iikiti\Extension\SsoScim\Exception\ScimException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hand-written SCIM 2.0 filter parser with a strict attribute allowlist.
 * Supports `eq` comparisons joined by `and`, including Entra's
 * `emails[type eq "work"].value eq "..."` form. Never concatenates SQL.
 */
final readonly class ScimFilterParser
{
	public const int MAX_FILTER_LENGTH = 1024;

	/** @var list<string> */
	public const array USER_ALLOWED_ATTRIBUTES = [
		'username',
		'externalid',
		'id',
		'emails.value',
		'emails[type eq "work"].value',
		'active',
	];

	/** @var list<string> */
	public const array GROUP_ALLOWED_ATTRIBUTES = [
		'displayname',
		'externalid',
		'id',
	];

	/**
	 * Parses a SCIM filter expression into a list of normalized `and`-joined
	 * equality predicates: `[['attribute' => string, 'value' => string|bool], ...]`.
	 *
	 * @param list<string> $allowedAttributes
	 *
	 * @return list<array{attribute: string, value: string|bool}>
	 */
	public function parse(string $filter, array $allowedAttributes): array
	{
		$trimmed = trim($filter);
		if ('' === $trimmed) {
			return [];
		}
		if (strlen($trimmed) > self::MAX_FILTER_LENGTH) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Filter exceeds maximum length of 1024 characters.', 'invalidFilter');
		}

		$parts = $this->splitOnAnd($trimmed);
		$predicates = [];

		foreach ($parts as $clause) {
			$clause = $this->stripOuterParens(trim($clause));
			$predicates[] = $this->parseClause($clause, $allowedAttributes);
		}

		return $predicates;
	}

	/**
	 * Splits a filter string on top-level `and` tokens outside quotes and brackets.
	 *
	 * @return list<string>
	 */
	private function splitOnAnd(string $input): array
	{
		$parts = [];
		$buffer = '';
		$len = strlen($input);
		$inQuotes = false;
		$bracketDepth = 0;
		$parenDepth = 0;

		for ($i = 0; $i < $len; ++$i) {
			$ch = $input[$i];
			if ('"' === $ch && (0 === $i || '\\' !== $input[$i - 1])) {
				$inQuotes = !$inQuotes;
				$buffer .= $ch;
				continue;
			}
			if (!$inQuotes) {
				if ('[' === $ch) {
					++$bracketDepth;
				} elseif (']' === $ch) {
					--$bracketDepth;
				} elseif ('(' === $ch) {
					++$parenDepth;
				} elseif (')' === $ch) {
					--$parenDepth;
				}

				if (0 === $bracketDepth && 0 === $parenDepth && $i > 0 && ctype_space($input[$i - 1])) {
					$slice = substr($input, $i, 4);
					if (0 === strcasecmp(substr($slice, 0, 3), 'and') && isset($slice[3]) && ctype_space($slice[3])) {
						$parts[] = trim($buffer);
						$buffer = '';
						$i += 3;
						continue;
					}
				}
			}
			$buffer .= $ch;
		}

		if ($inQuotes || 0 !== $bracketDepth || 0 !== $parenDepth) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Malformed SCIM filter syntax.', 'invalidFilter');
		}

		if ('' !== trim($buffer)) {
			$parts[] = trim($buffer);
		}

		return $parts;
	}

	/**
	 * @param list<string> $allowedAttributes
	 *
	 * @return array{attribute: string, value: string|bool}
	 */
	private function parseClause(string $clause, array $allowedAttributes): array
	{
		// Match `<attr> eq <"string"|true|false>` (greedy attr so `emails[type eq "work"].value` stays intact).
		if (1 !== preg_match('/^([a-zA-Z0-9_.\[\]"\' =]+)\s+eq\s+(.+)$/i', $clause, $m)) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Unsupported or invalid filter clause: "%s".', $clause), 'invalidFilter');
		}

		$rawAttr = strtolower(preg_replace('/\s+/', ' ', trim($m[1])) ?? '');
		if (!\in_array($rawAttr, $allowedAttributes, true)) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Filter attribute "%s" is not supported.', $m[1]), 'invalidFilter');
		}

		$rawVal = trim($m[2]);
		if ('active' === $rawAttr) {
			$unquoted = trim($rawVal, '"');
			if (0 === strcasecmp($unquoted, 'true')) {
				return ['attribute' => 'active', 'value' => true];
			}
			if (0 === strcasecmp($unquoted, 'false')) {
				return ['attribute' => 'active', 'value' => false];
			}
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Filter value for "active" must be boolean.', 'invalidFilter');
		}

		if (strlen($rawVal) < 2 || '"' !== $rawVal[0] || '"' !== $rawVal[strlen($rawVal) - 1]) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'String filter values must be double-quoted.', 'invalidFilter');
		}

		$decoded = stripcslashes(substr($rawVal, 1, -1));

		return ['attribute' => $rawAttr, 'value' => $decoded];
	}

	private function stripOuterParens(string $s): string
	{
		while (str_starts_with($s, '(') && str_ends_with($s, ')')) {
			$s = trim(substr($s, 1, -1));
		}

		return $s;
	}
}
