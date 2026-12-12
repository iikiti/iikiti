<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Dlq;

use iikiti\CMS\Audit\AuditRecorder;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * Lists, inspects, retries, and discards messages in the Messenger `failed` transport (DLQ).
 *
 * Uses Symfony 8.2's FailedMessageRepository::prepareForRedispatch() on retry so
 * TrustStamp is preserved under `sign: true` and non-sendable/failure stamps are stripped.
 */
final readonly class MessengerDlqService
{
	public const int MAX_LIST_LIMIT = 100;
	public const int MAX_FILTER_SCAN = 500;
	public const int MAX_BULK_IDS = 50;

	public function __construct(
		#[Autowire(service: 'messenger.transport.failed')]
		private ReceiverInterface $failedReceiver,
		private MessageBusInterface $messageBus,
		private DlqPayloadRedactor $redactor,
		private ?AuditRecorder $auditRecorder = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	public function count(): int
	{
		if ($this->failedReceiver instanceof MessageCountAwareInterface) {
			try {
				return max(0, $this->failedReceiver->getMessageCount());
			} catch (\Throwable $exception) {
				$this->logger?->warning('Failed to count DLQ messages: {error}', ['error' => $exception->getMessage()]);

				return 0;
			}
		}

		if ($this->failedReceiver instanceof ListableReceiverInterface) {
			$count = 0;
			foreach ($this->failedReceiver->all(self::MAX_LIST_LIMIT) as $_) {
				++$count;
			}

			return $count;
		}

		return 0;
	}

	/**
	 * @return array{total:int,filteredCount:int,items:list<array<string,mixed>>,supported:bool}
	 */
	public function list(int $limit = 50, ?string $transportFilter = null, ?string $classFilter = null): array
	{
		if (!$this->failedReceiver instanceof ListableReceiverInterface) {
			return ['total' => 0, 'filteredCount' => 0, 'items' => [], 'supported' => false];
		}

		$boundedLimit = max(1, min(self::MAX_LIST_LIMIT, $limit));
		$transportFilter = null !== $transportFilter && '' !== trim($transportFilter) ? trim($transportFilter) : null;
		$classFilter = null !== $classFilter && '' !== trim($classFilter) ? strtolower(trim($classFilter)) : null;
		$hasFilter = null !== $transportFilter || null !== $classFilter;
		$scanLimit = $hasFilter ? self::MAX_FILTER_SCAN : $boundedLimit;

		$items = [];
		foreach ($this->failedReceiver->all($scanLimit) as $envelope) {
			$summary = $this->summarizeEnvelope($envelope);
			if (null !== $transportFilter && $summary['originalTransport'] !== $transportFilter) {
				continue;
			}
			if (null !== $classFilter && !str_contains(strtolower((string) $summary['messageClass']), $classFilter)) {
				continue;
			}
			$items[] = $summary;
			if (count($items) >= $boundedLimit) {
				break;
			}
		}

		return [
			'total' => $this->count(),
			'filteredCount' => count($items),
			'items' => $items,
			'supported' => true,
		];
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function inspect(int|string $id): ?array
	{
		$envelope = $this->findEnvelope($id);
		if (null === $envelope) {
			return null;
		}

		$summary = $this->summarizeEnvelope($envelope);
		$redeliveries = [];
		foreach ($envelope->all(RedeliveryStamp::class) as $stamp) {
			$redeliveries[] = [
				'retryCount' => $stamp->getRetryCount(),
				'redeliveredAt' => $stamp->getRedeliveredAt()->format(\DateTimeInterface::ATOM),
			];
		}

		$errorStamp = $envelope->last(ErrorDetailsStamp::class);
		$trace = null;
		if (null !== $errorStamp && null !== $errorStamp->getFlattenException()) {
			$frames = array_slice($errorStamp->getFlattenException()->getTrace(), 0, 15);
			$trace = array_map(static fn (array $frame): array => [
				'file' => (string) ($frame['file'] ?? ''),
				'line' => (int) ($frame['line'] ?? 0),
				'class' => (string) ($frame['class'] ?? ''),
				'function' => (string) ($frame['function'] ?? ''),
			], $frames);
		}

		$message = $envelope->getMessage();
		$payload = $message instanceof MessageDecodingFailedException ?
			['data' => '[Message could not be decoded]', 'truncated' => false] :
			$this->redactor->redactMessage($message);

		return array_merge($summary, [
			'redeliveries' => $redeliveries,
			'trace' => $trace,
			'payload' => $payload['data'],
			'payloadTruncated' => $payload['truncated'],
		]);
	}

	/**
	 * @return array{id:int|string,retried:bool,messageClass:string}
	 */
	public function retry(int|string $id): array
	{
		$envelope = $this->findEnvelope($id);
		if (null === $envelope) {
			throw new NotFoundHttpException(sprintf('Failed message "%s" not found.', (string) $id));
		}

		$message = $envelope->getMessage();
		if ($message instanceof MessageDecodingFailedException) {
			throw new UnprocessableEntityHttpException('Cannot retry a message that failed decoding. Discard it instead.');
		}

		$prepared = FailedMessageRepository::prepareForRedispatch($envelope);
		$this->messageBus->dispatch($prepared);
		$this->failedReceiver->ack($envelope);

		$this->auditRecorder?->record(
			sprintf('Retried failed Messenger message #%s (%s)', (string) $id, $message::class),
			'dlq_message_retried',
			'messenger_dlq',
			details: [
				'dlq_id' => (string) $id,
				'message_class' => $message::class,
			],
			siteId: 0,
		);

		return [
			'id' => $id,
			'retried' => true,
			'messageClass' => $message::class,
		];
	}

	public function discard(int|string $id): bool
	{
		$envelope = $this->findEnvelope($id);
		if (null === $envelope) {
			throw new NotFoundHttpException(sprintf('Failed message "%s" not found.', (string) $id));
		}

		$messageClass = $envelope->getMessage()::class;
		$this->failedReceiver->reject($envelope);

		$this->auditRecorder?->record(
			sprintf('Discarded failed Messenger message #%s (%s)', (string) $id, $messageClass),
			'dlq_message_discarded',
			'messenger_dlq',
			details: [
				'dlq_id' => (string) $id,
				'message_class' => $messageClass,
			],
			siteId: 0,
		);

		return true;
	}

	/**
	 * @param list<int|string> $ids
	 *
	 * @return list<array{id:int|string,ok:bool,error?:string}>
	 */
	public function bulkRetry(array $ids): array
	{
		if (count($ids) > self::MAX_BULK_IDS) {
			throw new UnprocessableEntityHttpException(sprintf('Cannot retry more than %d messages at once.', self::MAX_BULK_IDS));
		}

		$results = [];
		foreach ($ids as $id) {
			try {
				$this->retry($id);
				$results[] = ['id' => $id, 'ok' => true];
			} catch (\Throwable $exception) {
				$results[] = ['id' => $id, 'ok' => false, 'error' => $this->redactor->redactErrorMessage($exception->getMessage(), 200)];
			}
		}

		return $results;
	}

	/**
	 * @param list<int|string> $ids
	 *
	 * @return list<array{id:int|string,ok:bool,error?:string}>
	 */
	public function bulkDiscard(array $ids): array
	{
		if (count($ids) > self::MAX_BULK_IDS) {
			throw new UnprocessableEntityHttpException(sprintf('Cannot discard more than %d messages at once.', self::MAX_BULK_IDS));
		}

		$results = [];
		foreach ($ids as $id) {
			try {
				$this->discard($id);
				$results[] = ['id' => $id, 'ok' => true];
			} catch (\Throwable $exception) {
				$results[] = ['id' => $id, 'ok' => false, 'error' => $this->redactor->redactErrorMessage($exception->getMessage(), 200)];
			}
		}

		return $results;
	}

	private function findEnvelope(int|string $id): ?Envelope
	{
		if (!$this->failedReceiver instanceof ListableReceiverInterface) {
			return null;
		}

		$envelope = $this->failedReceiver->find($id);

		return $envelope instanceof Envelope ? $envelope : null;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function summarizeEnvelope(Envelope $envelope): array
	{
		$idStamp = $envelope->last(TransportMessageIdStamp::class);
		$failureStamp = $envelope->last(SentToFailureTransportStamp::class);
		$errorStamp = $envelope->last(ErrorDetailsStamp::class);
		$redeliveryStamp = $envelope->last(RedeliveryStamp::class);
		$message = $envelope->getMessage();
		$decodeFailed = $message instanceof MessageDecodingFailedException;

		return [
			'id' => $idStamp?->getId(),
			'messageClass' => $message::class,
			'originalTransport' => $failureStamp?->getOriginalReceiverName() ?? 'unknown',
			'failedAt' => $redeliveryStamp?->getRedeliveredAt()->format(\DateTimeInterface::ATOM),
			'retryCount' => $redeliveryStamp?->getRetryCount() ?? 0,
			'errorClass' => $decodeFailed ? MessageDecodingFailedException::class : ($errorStamp?->getExceptionClass() ?? ''),
			'errorMessage' => $this->redactor->redactErrorMessage(
				$decodeFailed ? $message->getMessage() : ($errorStamp?->getExceptionMessage() ?? ''),
			),
			'decodeFailed' => $decodeFailed,
		];
	}
}
