<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\Events\Entity\CheckinLog;
use iikiti\Extension\Events\Entity\EventTicket;
use iikiti\Extension\Events\Pipeline\EventsPipelineTriggerProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class TicketCheckinService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private AuditRecorder $auditRecorder,
		#[Autowire(env: 'APP_SECRET')]
		private string $appSecret,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
	) {
		$len = strlen(trim($this->appSecret));
		if (0 === $len || ('prod' === $this->environment && $len < 16)) {
			throw new \RuntimeException('APP_SECRET must be configured with at least 16 characters in production for ticket check-in token signing.');
		}
	}

	public function generateTicketCode(): string
	{
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$bytes = random_bytes(8);
		$code = '';
		for ($i = 0; $i < 8; ++$i) {
			$code .= $alphabet[ord($bytes[$i]) % strlen($alphabet)];
		}

		return sprintf('EVT-%s-%s', substr($code, 0, 4), substr($code, 4, 4));
	}

	/**
	 * Generates an HMAC-signed check-in token and returns [rawToken, sha256Hash].
	 * Only the hash should be persisted in the database.
	 *
	 * @return array{rawToken: string, tokenHash: string}
	 */
	public function mintCheckinToken(int $siteId, int $occurrenceId): array
	{
		$nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
		$payload = sprintf('v1.%d.%d.%s', $siteId, $occurrenceId, $nonce);
		$sig = hash_hmac('sha256', $payload, $this->deriveSiteKey($siteId));
		$raw = $payload.'.'.$sig;

		return [
			'rawToken' => $raw,
			'tokenHash' => hash('sha256', $raw),
		];
	}

	public function verifyTokenSignature(int $siteId, string $rawToken): bool
	{
		$parts = explode('.', $rawToken);
		if (5 !== count($parts) || 'v1' !== $parts[0]) {
			return false;
		}
		if ((int) $parts[1] !== $siteId) {
			return false;
		}
		$payload = implode('.', array_slice($parts, 0, 4));
		$expected = hash_hmac('sha256', $payload, $this->deriveSiteKey($siteId));

		return hash_equals($expected, $parts[4]);
	}

	/**
	 * Atomically validates and checks in a ticket by signed token or human-readable code.
	 *
	 * @return array{outcome: string, ticket: array<string, mixed>|null}
	 */
	public function scanAndCheckIn(
		int $siteId,
		string $tokenOrCode,
		?int $expectedOccurrenceId,
		?int $scannerUserId,
		?string $deviceLabel = null,
	): array {
		$input = trim($tokenOrCode);
		if ('' === $input) {
			return ['outcome' => CheckinLog::OUTCOME_INVALID, 'ticket' => null];
		}

		$isSignedToken = str_starts_with($input, 'v1.');
		if ($isSignedToken && !$this->verifyTokenSignature($siteId, $input)) {
			$this->recordLog($siteId, null, $expectedOccurrenceId, $scannerUserId, CheckinLog::OUTCOME_INVALID, $deviceLabel);

			return ['outcome' => CheckinLog::OUTCOME_INVALID, 'ticket' => null];
		}

		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $input, $isSignedToken, $expectedOccurrenceId, $scannerUserId, $deviceLabel): array {
			$qb = $this->entityManager->createQueryBuilder()->
				select('t')->
				from(EventTicket::class, 't')->
				where('t.siteId = :siteId');

			if ($isSignedToken) {
				$qb->andWhere('t.checkinTokenHash = :hash')->
					setParameter('hash', hash('sha256', $input));
			} else {
				$qb->andWhere('t.ticketCode = :code')->
					setParameter('code', strtoupper($input));
			}

			/** @var EventTicket|null $ticket */
			$ticket = $qb->setParameter('siteId', $siteId)->
				getQuery()->
				setLockMode(LockMode::PESSIMISTIC_WRITE)->
				getOneOrNullResult();

			if (null === $ticket) {
				$log = new CheckinLog($siteId, null, $expectedOccurrenceId, $scannerUserId, CheckinLog::OUTCOME_INVALID, $deviceLabel);
				$this->entityManager->persist($log);
				$this->entityManager->flush();

				return ['outcome' => CheckinLog::OUTCOME_INVALID, 'ticket' => null];
			}

			if (null !== $expectedOccurrenceId && $ticket->getOccurrenceId() !== $expectedOccurrenceId) {
				$log = new CheckinLog($siteId, $ticket->getId(), $expectedOccurrenceId, $scannerUserId, CheckinLog::OUTCOME_WRONG_OCCURRENCE, $deviceLabel);
				$this->entityManager->persist($log);
				$this->entityManager->flush();

				return ['outcome' => CheckinLog::OUTCOME_WRONG_OCCURRENCE, 'ticket' => $ticket];
			}

			if (EventTicket::STATUS_CANCELLED === $ticket->getStatus() || EventTicket::STATUS_REFUNDED === $ticket->getStatus()) {
				$log = new CheckinLog($siteId, $ticket->getId(), $ticket->getOccurrenceId(), $scannerUserId, CheckinLog::OUTCOME_CANCELLED, $deviceLabel);
				$this->entityManager->persist($log);
				$this->entityManager->flush();

				return ['outcome' => CheckinLog::OUTCOME_CANCELLED, 'ticket' => $ticket];
			}

			if (EventTicket::STATUS_CHECKED_IN === $ticket->getStatus()) {
				$log = new CheckinLog($siteId, $ticket->getId(), $ticket->getOccurrenceId(), $scannerUserId, CheckinLog::OUTCOME_DUPLICATE, $deviceLabel);
				$this->entityManager->persist($log);
				$this->entityManager->flush();

				return ['outcome' => CheckinLog::OUTCOME_DUPLICATE, 'ticket' => $ticket];
			}

			$ticket->markCheckedIn($scannerUserId);
			$log = new CheckinLog($siteId, $ticket->getId(), $ticket->getOccurrenceId(), $scannerUserId, CheckinLog::OUTCOME_SUCCESS, $deviceLabel);
			$this->entityManager->persist($log);
			$this->entityManager->flush();

			return ['outcome' => CheckinLog::OUTCOME_SUCCESS, 'ticket' => $ticket];
		});

		$ticket = $result['ticket'];
		$outcome = $result['outcome'];

		if (CheckinLog::OUTCOME_SUCCESS === $outcome && null !== $ticket) {
			$this->auditRecorder->record(
				action: 'events_ticket_checked_in',
				summary: sprintf('Checked in ticket %s', $ticket->getTicketCode()),
				objectType: 'events_tickets',
				objectId: $ticket->getId(),
				siteId: $siteId,
			);

			// Post-commit pipeline trigger (never emit raw check-in token or hash).
			$this->pipelineDispatcher?->dispatch(
				siteId: $siteId,
				triggerKey: EventsPipelineTriggerProvider::TRIGGER_TICKET_CHECKED_IN,
				triggerPayload: [
					'site_id' => $siteId,
					'ticket_id' => $ticket->getId(),
					'ticket_code' => $ticket->getTicketCode(),
					'booking_id' => $ticket->getBookingId(),
					'event_id' => $ticket->getEventId(),
					'occurrence_id' => $ticket->getOccurrenceId(),
					'tier_id' => $ticket->getTierId(),
					'holder_name' => $ticket->getHolderName(),
					'holder_email' => $ticket->getHolderEmail(),
					'checked_in_by_user_id' => $scannerUserId,
					'checked_in_at' => $ticket->getCheckedInAt()?->format(\DateTimeInterface::ATOM),
				],
				idempotencyKey: sprintf('evt_checkin:%d:%d', $siteId, $ticket->getId() ?? 0),
			);
		}

		return [
			'outcome' => $outcome,
			'ticket' => null === $ticket ? null : [
				'id' => $ticket->getId(),
				'ticketCode' => $ticket->getTicketCode(),
				'holderName' => $ticket->getHolderName(),
				'status' => $ticket->getStatus(),
				'occurrenceId' => $ticket->getOccurrenceId(),
				'checkedInAt' => $ticket->getCheckedInAt()?->format(\DateTimeInterface::ATOM),
			],
		];
	}

	/**
	 * Deterministic, CSP-safe inline SVG badge encoding a compact visual matrix
	 * derived from the token payload without any external network requests.
	 */
	public function renderCodeMatrixSvg(string $payload, int $size = 160): string
	{
		$hash = hash('sha256', $payload, true);
		$modules = 21;
		$cell = $size / $modules;
		$rects = [];

		for ($r = 0; $r < $modules; ++$r) {
			for ($c = 0; $c < $modules; ++$c) {
				$inFinder = ($r < 7 && $c < 7) || ($r < 7 && $c >= $modules - 7) || ($r >= $modules - 7 && $c < 7);
				if ($inFinder) {
					$lr = $r >= $modules - 7 ? $r - ($modules - 7) : $r;
					$lc = $c >= $modules - 7 ? $c - ($modules - 7) : $c;
					$filled = 0 === $lr || 6 === $lr || 0 === $lc || 6 === $lc || ($lr >= 2 && $lr <= 4 && $lc >= 2 && $lc <= 4);
				} else {
					$bitIndex = ($r * $modules + $c) % 256;
					$byte = ord($hash[intdiv($bitIndex, 8)]);
					$filled = 1 === (($byte >> ($bitIndex % 8)) & 1);
				}
				if ($filled) {
					$rects[] = sprintf('<rect x="%.2f" y="%.2f" width="%.2f" height="%.2f" fill="#111"/>', $c * $cell, $r * $cell, $cell, $cell);
				}
			}
		}

		return sprintf(
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" role="img" aria-label="Ticket Check-in Code"><rect width="%d" height="%d" fill="#fff"/>%s</svg>',
			$size,
			$size,
			$size,
			$size,
			$size,
			$size,
			implode('', $rects),
		);
	}

	private function recordLog(
		int $siteId,
		?int $ticketId,
		?int $occurrenceId,
		?int $userId,
		string $outcome,
		?string $deviceLabel,
	): void {
		$log = new CheckinLog($siteId, $ticketId, $occurrenceId, $userId, $outcome, $deviceLabel);
		$this->entityManager->persist($log);
		$this->entityManager->flush();
	}

	private function deriveSiteKey(int $siteId): string
	{
		return hash_hkdf('sha256', $this->appSecret, 32, sprintf('iikiti-events-checkin:%d', $siteId));
	}
}
