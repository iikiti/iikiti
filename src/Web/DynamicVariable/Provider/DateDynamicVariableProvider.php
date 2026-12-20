<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable\Provider;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\DynamicVariable\ContextAwareDynamicVariableProviderInterface;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableContext;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableDefinition;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolutionResult;

/**
 * Provides safe, timezone-aware `{{date.*}}` dynamic variables with cache TTL
 * capping (`maxAge` set to seconds until next midnight or Jan 1).
 */
final readonly class DateDynamicVariableProvider implements ContextAwareDynamicVariableProviderInterface
{
	public function getNamespace(): string
	{
		return 'date';
	}

	public function definitionsForSite(?Site $site): array
	{
		$now = $this->resolveNow($site, null);

		return [
			new DynamicVariableDefinition('date', 'year', 'Current Year', 'Date & Time', 'Four-digit year in the site timezone', ['plain', 'time_element'], $now->format('Y')),
			new DynamicVariableDefinition('date', 'today', 'Today', 'Date & Time', 'Current date in the site timezone', ['plain', 'iso', 'long', 'short', 'time_element'], $now->format('F j, Y')),
			new DynamicVariableDefinition('date', 'month', 'Current Month Number', 'Date & Time', 'Two-digit month number (01-12)', ['plain'], $now->format('m')),
			new DynamicVariableDefinition('date', 'month_name', 'Current Month Name', 'Date & Time', 'Full month name', ['plain'], $now->format('F')),
			new DynamicVariableDefinition('date', 'day', 'Current Day', 'Date & Time', 'Day of month (01-31)', ['plain'], $now->format('d')),
			new DynamicVariableDefinition('date', 'iso', 'Current ISO Date', 'Date & Time', 'ISO-8601 date (YYYY-MM-DD)', ['plain', 'time_element'], $now->format('Y-m-d')),
		];
	}

	public function resolveBatch(array $requests, ?Site $site): DynamicVariableResolutionResult
	{
		return $this->resolveBatchWithContext($requests, new DynamicVariableContext(site: $site));
	}

	public function resolveBatchWithContext(array $requests, DynamicVariableContext $context): DynamicVariableResolutionResult
	{
		if ([] === $requests) {
			return new DynamicVariableResolutionResult();
		}

		$now = $this->resolveNow($context->site, $context->now);
		$values = [];
		$htmlTokens = [];
		$onlyYear = true;
		$resolvedAny = false;

		foreach ($requests as $req) {
			$key = $req['key'];
			$format = $req['format'] ?? 'plain';
			[$val, $isHtml] = $this->formatDateToken($now, $key, $format);
			if (null === $val) {
				continue;
			}
			$resolvedAny = true;
			if ('year' !== $key) {
				$onlyYear = false;
			}
			$values[$req['token']] = $val;
			if ($isHtml) {
				$htmlTokens[$req['token']] = true;
			}
		}

		$maxAge = null;
		if ($resolvedAny) {
			$maxAge = $onlyYear ?
				$this->secondsUntilNextYear($now) :
				$this->secondsUntilNextMidnight($now);
		}

		return new DynamicVariableResolutionResult(
			values: $values,
			htmlTokens: $htmlTokens,
			cacheTags: [],
			cacheable: true,
			uncacheableReason: null,
			maxAge: $maxAge,
		);
	}

	/**
	 * @return array{0:?string, 1:bool}
	 */
	private function formatDateToken(\DateTimeImmutable $now, string $key, string $format): array
	{
		$iso = match ($key) {
			'year' => $now->format('Y'),
			'today' => $now->format('Y-m-d'),
			'month' => $now->format('m'),
			'month_name' => $now->format('Y-m'),
			'day' => $now->format('d'),
			'iso' => $now->format('Y-m-d'),
			default => null,
		};
		if (null === $iso) {
			return [null, false];
		}

		$plain = match ($key) {
			'year' => $now->format('Y'),
			'today' => match ($format) {
				'iso' => $now->format('Y-m-d'),
				'short' => $now->format('M j, Y'),
				'long', 'plain', 'time_element' => $now->format('F j, Y'),
				default => $now->format('F j, Y'),
			},
			'month' => $now->format('m'),
			'month_name' => $now->format('F'),
			'day' => $now->format('d'),
			'iso' => $now->format('Y-m-d'),
		};

		if ('time_element' === $format) {
			$escapedIso = htmlspecialchars($iso, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$escapedPlain = htmlspecialchars($plain, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

			return ['<time datetime="'.$escapedIso.'">'.$escapedPlain.'</time>', true];
		}

		return [$plain, false];
	}

	private function resolveNow(?Site $site, ?\DateTimeImmutable $now): \DateTimeImmutable
	{
		$tz = $this->resolveTimeZone($site);
		$base = $now ?? new \DateTimeImmutable('now', $tz);

		return $base->setTimezone($tz);
	}

	private function resolveTimeZone(?Site $site): \DateTimeZone
	{
		if (null !== $site) {
			foreach ($site->getProperties() as $prop) {
				if ('timezone' !== $prop->getName() || $prop->isSecret()) {
					continue;
				}
				$raw = $prop->getValue();
				if (is_string($raw) && '' !== trim($raw)) {
					try {
						return new \DateTimeZone(trim($raw));
					} catch (\Throwable) {
					}
				}
				break;
			}
		}

		return new \DateTimeZone('UTC');
	}

	private function secondsUntilNextMidnight(\DateTimeImmutable $now): int
	{
		$nextMidnight = $now->modify('tomorrow midnight');

		return max(1, $nextMidnight->getTimestamp() - $now->getTimestamp());
	}

	private function secondsUntilNextYear(\DateTimeImmutable $now): int
	{
		$nextYear = new \DateTimeImmutable(((int) $now->format('Y') + 1).'-01-01 00:00:00', $now->getTimezone());

		return max(1, $nextYear->getTimestamp() - $now->getTimestamp());
	}
}
