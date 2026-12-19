<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Service;

use iikiti\CMS\Profiler\ProfilerTimer;

/**
 * Zero-dependency RFC 5545 RRULE / EXDATE expander with DST-safe wall-clock
 * preservation and strict horizon/count guardrails against DoS rules.
 */
final class RecurrenceExpander
{
	public function __construct(
		private readonly ?ProfilerTimer $profilerTimer = null,
	) {
	}
	public const int DEFAULT_HORIZON_MONTHS = 12;
	public const int MAX_HORIZON_MONTHS = 24;
	public const int MAX_OCCURRENCES = 365;

	/** @var array<string, int> */
	private const array WEEKDAY_MAP = [
		'SU' => 0,
		'MO' => 1,
		'TU' => 2,
		'WE' => 3,
		'TH' => 4,
		'FR' => 5,
		'SA' => 6,
	];

	/**
	 * @param list<string> $exdates ISO-8601 dates/datetimes or YYYYMMDDTHHMMSSZ strings
	 *
	 * @return list<array{occurrenceKey: string, startAt: \DateTimeImmutable, endAt: \DateTimeImmutable}>
	 */
	public function expand(
		\DateTimeImmutable $startAtUtc,
		\DateTimeImmutable $endAtUtc,
		string $timezone,
		?string $rrule,
		array $exdates = [],
		?\DateTimeImmutable $horizonEndUtc = null,
		int $maxOccurrences = self::MAX_OCCURRENCES,
	): array {
		$fn = function () use ($startAtUtc, $endAtUtc, $timezone, $rrule, $exdates, $horizonEndUtc, $maxOccurrences): array {
			$tz = new \DateTimeZone($timezone);
			$utc = new \DateTimeZone('UTC');

			$startUtc = $startAtUtc->setTimezone($utc);
			$endUtc = $endAtUtc->setTimezone($utc);
			if ($endUtc <= $startUtc) {
				$endUtc = $startUtc->modify('+1 hour');
			}
			$durationSeconds = $endUtc->getTimestamp() - $startUtc->getTimestamp();

			$ruleStr = null !== $rrule ? trim($rrule) : '';
			if ('' === $ruleStr) {
				return [[
					'occurrenceKey' => $this->formatKey($startUtc),
					'startAt' => $startUtc,
					'endAt' => $endUtc,
				]];
			}

			$rule = $this->parseRrule($ruleStr);
			$freq = $rule['FREQ'] ?? '';
			if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
				throw new \InvalidArgumentException(sprintf('Unsupported RRULE FREQ "%s".', $freq));
			}

			$interval = max(1, (int) ($rule['INTERVAL'] ?? 1));
			$countLimit = isset($rule['COUNT']) ? max(1, min(self::MAX_OCCURRENCES, (int) $rule['COUNT'])) : self::MAX_OCCURRENCES;
			$limit = max(1, min(self::MAX_OCCURRENCES, $maxOccurrences, $countLimit));

			$hardMaxHorizon = $startUtc->modify(sprintf('+%d months', self::MAX_HORIZON_MONTHS));
			$defaultHorizon = $startUtc->modify(sprintf('+%d months', self::DEFAULT_HORIZON_MONTHS));
			$effectiveHorizon = null !== $horizonEndUtc ? $horizonEndUtc->setTimezone($utc) : $defaultHorizon;
			if ($effectiveHorizon > $hardMaxHorizon) {
				$effectiveHorizon = $hardMaxHorizon;
			}

			if (isset($rule['UNTIL'])) {
				$until = $this->parseUntil($rule['UNTIL'], $tz, $utc);
				if (null !== $until && $until < $effectiveHorizon) {
					$effectiveHorizon = $until;
				}
			}

			$excludedKeys = [];
			foreach ($exdates as $raw) {
				$parsed = $this->parseExdate($raw, $tz, $utc);
				if (null !== $parsed) {
					$excludedKeys[$this->formatKey($parsed)] = true;
					$excludedKeys[$parsed->setTimezone($tz)->format('Y-m-d')] = true;
				}
			}

			$byDay = $this->parseByDay($rule['BYDAY'] ?? null);
			$byMonthDay = $this->parseIntList($rule['BYMONTHDAY'] ?? null, 1, 31);
			$byMonth = $this->parseIntList($rule['BYMONTH'] ?? null, 1, 12);

			// Preserve local wall-clock time across DST transitions.
			$anchorLocal = $startUtc->setTimezone($tz);
			$anchorDay = (int) $anchorLocal->format('j');
			$anchorMonth = (int) $anchorLocal->format('n');
			$hour = (int) $anchorLocal->format('H');
			$minute = (int) $anchorLocal->format('i');
			$second = (int) $anchorLocal->format('s');

			$results = [];
			$emitted = 0;
			$safetyIterations = 0;
			$maxIterations = 2000;

			$cursor = $anchorLocal;
			while ($emitted < $limit && $safetyIterations < $maxIterations) {
				++$safetyIterations;
				$candidates = $this->candidatesForStep($cursor, $freq, $hour, $minute, $second, $tz, $byDay, $byMonthDay, $byMonth);

				foreach ($candidates as $localStart) {
					if ($localStart < $anchorLocal) {
						continue;
					}
					$occStartUtc = $localStart->setTimezone($utc);
					if ($occStartUtc > $effectiveHorizon) {
						break 2;
					}

					$key = $this->formatKey($occStartUtc);
					$localDate = $localStart->format('Y-m-d');
					++$emitted;
					if (!isset($excludedKeys[$key]) && !isset($excludedKeys[$localDate])) {
						$results[] = [
							'occurrenceKey' => $key,
							'startAt' => $occStartUtc,
							'endAt' => $occStartUtc->modify(sprintf('+%d seconds', $durationSeconds)),
						];
					}
					if ($emitted >= $limit) {
						break 2;
					}
				}

				$cursor = match ($freq) {
					'DAILY' => $cursor->modify(sprintf('+%d days', $interval)),
					'WEEKLY' => $cursor->modify(sprintf('+%d weeks', $interval)),
					'MONTHLY' => $this->advanceMonth($cursor, $interval, $anchorDay),
					'YEARLY' => $this->advanceYear($cursor, $interval, $anchorMonth, $anchorDay),
				};

				if ($cursor->setTimezone($utc) > $effectiveHorizon->modify('+1 month')) {
					break;
				}
			}

			return $results;
		};

		return null !== $this->profilerTimer ? $this->profilerTimer->measure('iikiti.events.occurrence_expand', $fn, 'events') : $fn();
	}

	/**
	 * @return array<string, string>
	 */
	private function parseRrule(string $rrule): array
	{
		$normalized = preg_replace('/^RRULE:/i', '', trim($rrule)) ?? trim($rrule);
		if (1 === preg_match('/[\r\n\0]/', $normalized)) {
			throw new \InvalidArgumentException('RRULE must not contain control characters.');
		}

		$parts = [];
		foreach (explode(';', $normalized) as $segment) {
			$segment = trim($segment);
			if ('' === $segment) {
				continue;
			}
			$eqPos = strpos($segment, '=');
			if (false === $eqPos) {
				continue;
			}
			$k = strtoupper(trim(substr($segment, 0, $eqPos)));
			$v = strtoupper(trim(substr($segment, $eqPos + 1)));
			$parts[$k] = $v;
		}

		return $parts;
	}

	/**
	 * @param list<int> $byDay
	 * @param list<int> $byMonthDay
	 * @param list<int> $byMonth
	 *
	 * @return list<\DateTimeImmutable>
	 */
	private function candidatesForStep(
		\DateTimeImmutable $cursor,
		string $freq,
		int $hour,
		int $minute,
		int $second,
		\DateTimeZone $tz,
		array $byDay,
		array $byMonthDay,
		array $byMonth,
	): array {
		if ('YEARLY' === $freq && [] !== $byMonth) {
			$year = (int) $cursor->format('Y');
			$out = [];
			foreach ($byMonth as $month) {
				$days = [] !== $byMonthDay ? $byMonthDay : [(int) $cursor->format('d')];
				foreach ($days as $day) {
					if (!checkdate($month, $day, $year)) {
						continue;
					}
					$out[] = (new \DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second), $tz));
				}
			}

			return $out;
		}

		if ([] !== $byMonth && !in_array((int) $cursor->format('n'), $byMonth, true)) {
			return [];
		}

		if ('WEEKLY' === $freq && [] !== $byDay) {
			// Start of week (Sunday) in local timezone.
			$dow = (int) $cursor->format('w');
			$weekStart = $cursor->modify(sprintf('-%d days', $dow));
			$out = [];
			$sorted = $byDay;
			sort($sorted);
			foreach ($sorted as $targetDow) {
				$candidate = $weekStart->modify(sprintf('+%d days', $targetDow));
				$out[] = $candidate->setTime($hour, $minute, $second);
			}

			return $out;
		}

		if ('MONTHLY' === $freq && [] !== $byMonthDay) {
			$year = (int) $cursor->format('Y');
			$month = (int) $cursor->format('n');
			$out = [];
			foreach ($byMonthDay as $day) {
				if (!checkdate($month, $day, $year)) {
					continue;
				}
				$out[] = new \DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second), $tz);
			}

			return $out;
		}

		if ([] !== $byDay && !in_array((int) $cursor->format('w'), $byDay, true)) {
			return [];
		}

		return [$cursor->setTime($hour, $minute, $second)];
	}

	private function advanceMonth(\DateTimeImmutable $cursor, int $interval, int $anchorDay): \DateTimeImmutable
	{
		$first = $cursor->setDate((int) $cursor->format('Y'), (int) $cursor->format('n'), 1);
		$next = $first->modify(sprintf('+%d months', $interval));
		$day = min($anchorDay, (int) $next->format('t'));

		return $next->setDate((int) $next->format('Y'), (int) $next->format('n'), $day)->
			setTime((int) $cursor->format('H'), (int) $cursor->format('i'), (int) $cursor->format('s'));
	}

	private function advanceYear(\DateTimeImmutable $cursor, int $interval, int $anchorMonth, int $anchorDay): \DateTimeImmutable
	{
		$targetYear = (int) $cursor->format('Y') + $interval;
		$day = checkdate($anchorMonth, $anchorDay, $targetYear) ? $anchorDay : 28;

		return $cursor->setDate($targetYear, $anchorMonth, $day);
	}

	/**
	 * @return list<int>
	 */
	private function parseByDay(?string $raw): array
	{
		if (null === $raw || '' === $raw) {
			return [];
		}
		$days = [];
		foreach (explode(',', $raw) as $token) {
			$clean = trim($token);
			if (1 === preg_match('/^[+-]?\d+[A-Z]{2}$/', $clean)) {
				throw new \InvalidArgumentException(sprintf('Ordinal BYDAY specifier "%s" is not supported.', $clean));
			}
			if (isset(self::WEEKDAY_MAP[$clean])) {
				$days[] = self::WEEKDAY_MAP[$clean];
			}
		}

		return array_values(array_unique($days));
	}

	/**
	 * @return list<int>
	 */
	private function parseIntList(?string $raw, int $min, int $max): array
	{
		if (null === $raw || '' === $raw) {
			return [];
		}
		$out = [];
		foreach (explode(',', $raw) as $token) {
			$val = (int) trim($token);
			if ($val >= $min && $val <= $max) {
				$out[] = $val;
			}
		}
		sort($out);

		return array_values(array_unique($out));
	}

	private function parseUntil(string $raw, \DateTimeZone $tz, \DateTimeZone $utc): ?\DateTimeImmutable
	{
		$raw = trim($raw);
		if (1 === preg_match('/^\d{8}T\d{6}Z$/', $raw)) {
			$dt = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', $raw, $utc);

			return false !== $dt ? $dt : null;
		}
		if (1 === preg_match('/^\d{8}$/', $raw)) {
			$d = \DateTimeImmutable::createFromFormat('Ymd', $raw, $tz);

			return false !== $d ? $d->setTime(23, 59, 59)->setTimezone($utc) : null;
		}
		try {
			return new \DateTimeImmutable($raw, $tz)->setTimezone($utc);
		} catch (\Throwable) {
			return null;
		}
	}

	private function parseExdate(string $raw, \DateTimeZone $tz, \DateTimeZone $utc): ?\DateTimeImmutable
	{
		$raw = trim($raw);
		if (1 === preg_match('/^\d{8}T\d{6}Z$/', $raw)) {
			$dt = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', $raw, $utc);

			return false !== $dt ? $dt : null;
		}
		try {
			return new \DateTimeImmutable($raw, $tz)->setTimezone($utc);
		} catch (\Throwable) {
			return null;
		}
	}

	public function formatKey(\DateTimeImmutable $utcDate): string
	{
		return $utcDate->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
	}
}
