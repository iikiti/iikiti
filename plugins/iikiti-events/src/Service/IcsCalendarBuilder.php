<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Service;

use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventOccurrence;

/**
 * RFC 5545 compliant iCalendar (.ics) builder with strict escaping,
 * CR/LF/NUL injection stripping, and 75-octet CRLF line folding.
 */
final class IcsCalendarBuilder
{
	public function __construct(
		private readonly ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @param list<array{
	 *   uid: string,
	 *   summary: string,
	 *   startAtUtc: \DateTimeImmutable,
	 *   endAtUtc: \DateTimeImmutable,
	 *   description?: string,
	 *   location?: string,
	 *   url?: string,
	 *   status?: string,
	 *   rrule?: string|null
	 * }> $vevents
	 */
	public function buildCalendar(
		string $prodId,
		array $vevents,
		string $method = 'PUBLISH',
		?string $calendarName = null,
	): string {
		$fn = function () use ($prodId, $vevents, $method, $calendarName): string {
			$safeMethod = in_array(strtoupper($method), ['PUBLISH', 'REQUEST', 'CANCEL'], true) ? strtoupper($method) : 'PUBLISH';
			$lines = [
				'BEGIN:VCALENDAR',
				'VERSION:2.0',
				'PRODID:'.$this->stripControl($prodId),
				'CALSCALE:GREGORIAN',
				'METHOD:'.$safeMethod,
			];
			if (null !== $calendarName && '' !== trim($calendarName)) {
				$lines[] = 'X-WR-CALNAME:'.$this->escapeText($calendarName);
			}

			$dtStamp = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
			$utc = new \DateTimeZone('UTC');

			foreach ($vevents as $ev) {
				$lines[] = 'BEGIN:VEVENT';
				$lines[] = 'UID:'.$this->sanitizeUid($ev['uid']);
				$lines[] = 'DTSTAMP:'.$dtStamp;
				$lines[] = 'DTSTART:'.$ev['startAtUtc']->setTimezone($utc)->format('Ymd\THis\Z');
				$lines[] = 'DTEND:'.$ev['endAtUtc']->setTimezone($utc)->format('Ymd\THis\Z');
				$lines[] = 'SUMMARY:'.$this->escapeText($ev['summary']);
				if (isset($ev['description']) && '' !== $ev['description']) {
					$lines[] = 'DESCRIPTION:'.$this->escapeText($ev['description']);
				}
				if (isset($ev['location']) && '' !== $ev['location']) {
					$lines[] = 'LOCATION:'.$this->escapeText($ev['location']);
				}
				if (isset($ev['url']) && '' !== $ev['url']) {
					$safeUrl = UriHelper::sanitizeWebUrl($this->stripControl($ev['url']), ['https', 'http'], false);
					if (null !== $safeUrl) {
						$lines[] = 'URL:'.$safeUrl;
					}
				}
				if (isset($ev['status']) && '' !== $ev['status']) {
					$status = match (strtolower($ev['status'])) {
						'cancelled', 'canceled' => 'CANCELLED',
						'tentative', 'postponed' => 'TENTATIVE',
						default => 'CONFIRMED',
					};
					$lines[] = 'STATUS:'.$status;
				}
				if (isset($ev['rrule']) && '' !== $ev['rrule']) {
					$rrule = strtoupper(preg_replace('/^RRULE:/i', '', $this->stripControl($ev['rrule'])) ?? '');
					if ('' !== $rrule && 1 === preg_match('/^[A-Z0-9;=,+-]+$/', $rrule)) {
						$lines[] = 'RRULE:'.$rrule;
					}
				}
				$lines[] = 'END:VEVENT';
			}

			$lines[] = 'END:VCALENDAR';

			$folded = array_map($this->foldLine(...), $lines);

			return implode("\r\n", $folded)."\r\n";
		};

		return null !== $this->profilerTimer ? $this->profilerTimer->measure('iikiti.events.ics_build', $fn, 'events') : $fn();
	}

	public function buildForEvent(Event $event, string $host, ?EventOccurrence $occurrence = null, ?string $canonicalUrl = null): string
	{
		$start = $occurrence?->getStartAt() ?? $event->getStartAt();
		$end = $occurrence?->getEndAt() ?? $event->getEndAt();
		if (null === $start || null === $end) {
			return $this->buildCalendar('-//iikiti CMS//Events//EN', []);
		}

		$uidSuffix = null !== $occurrence ? $occurrence->getOccurrenceKey() : 'master';
		$location = $occurrence?->getVenueOverride() ?? $event->getVenueName() ?? $occurrence?->getOnlineUrlOverride() ?? $event->getOnlineUrl() ?? '';

		return $this->buildCalendar('-//iikiti CMS//Events//EN', [[
			'uid' => sprintf('event-%d-%s@%s', $event->getId() ?? 0, $uidSuffix, $this->sanitizeHost($host)),
			'summary' => $event->getTitle(),
			'startAtUtc' => $start,
			'endAtUtc' => $end,
			'description' => $event->getDescription(),
			'location' => $location,
			'url' => $canonicalUrl ?? '',
			'status' => $occurrence?->getStatus() ?? $event->getStatus(),
			'rrule' => null === $occurrence ? $event->getRrule() : null,
		]]);
	}

	public function buildForBooking(
		EventBooking $booking,
		string $title,
		\DateTimeImmutable $startAtUtc,
		\DateTimeImmutable $endAtUtc,
		string $host,
		string $description = '',
		string $location = '',
		bool $cancel = false,
	): string {
		return $this->buildCalendar(
			prodId: '-//iikiti CMS//Events//EN',
			vevents: [[
				'uid' => sprintf('booking-%s@%s', $booking->getBookingNumber(), $this->sanitizeHost($host)),
				'summary' => $title,
				'startAtUtc' => $startAtUtc,
				'endAtUtc' => $endAtUtc,
				'description' => $description,
				'location' => $location,
				'status' => $cancel ? 'CANCELLED' : 'CONFIRMED',
			]],
			method: $cancel ? 'CANCEL' : 'PUBLISH',
		);
	}

	public function escapeText(string $value): string
	{
		$cleaned = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $value);
		$cleaned = str_replace('\\', '\\\\', $cleaned);
		$cleaned = str_replace([';', ','], ['\\;', '\\,'], $cleaned);

		return str_replace("\n", '\\n', $cleaned);
	}

	public function stripControl(string $value): string
	{
		return preg_replace('/[\r\n\0]+/', '', $value) ?? '';
	}

	/**
	 * RFC 5545 §3.1 line folding at 75 octets (UTF-8 safe).
	 */
	public function foldLine(string $line): string
	{
		if (strlen($line) <= 75) {
			return $line;
		}

		$out = '';
		$current = '';
		$maxOctets = 75;
		$split = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
		$chars = false !== $split ? $split : [];

		foreach ($chars as $char) {
			if (strlen($current) + strlen($char) > $maxOctets) {
				$out .= $current."\r\n ";
				$current = $char;
				$maxOctets = 74; // Account for leading single space continuation octet.
			} else {
				$current .= $char;
			}
		}

		return $out.$current;
	}

	private function sanitizeHost(string $host): string
	{
		$clean = strtolower(preg_replace('/[^a-z0-9.-]/i', '', $host) ?? '');

		return '' !== $clean ? $clean : 'localhost';
	}

	private function sanitizeUid(string $uid): string
	{
		$stripped = $this->stripControl($uid);
		if (str_contains($stripped, '@')) {
			[$local, $host] = explode('@', $stripped, 2);

			return $local.'@'.$this->sanitizeHost($host);
		}

		return $stripped;
	}
}
