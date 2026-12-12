<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Maintenance;

use iikiti\CMS\Maintenance\Dlq\DlqPayloadRedactor;
use iikiti\CMS\Maintenance\Dlq\MessengerDlqService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class MessengerDlqServiceTest extends TestCase
{
	public function testRedactorMasksSecretsAndDsns(): void
	{
		$redactor = new DlqPayloadRedactor();
		$msg = new class {
			public string $apiKey = 'sk_live_secret123';
			public string $password = 'hunter2';
			public string $dsn = 'postgres://user:supersecret@127.0.0.1:5432/app';
			public string $safeField = 'visible';
		};

		$result = $redactor->redactMessage($msg);
		self::assertFalse($result['truncated']);
		self::assertIsArray($result['data']);
		self::assertSame('[REDACTED]', $result['data']['apiKey']);
		self::assertSame('[REDACTED]', $result['data']['password']);
		self::assertSame('[REDACTED]', $result['data']['dsn']);
		self::assertSame('visible', $result['data']['safeField']);

		$err = $redactor->redactErrorMessage('Failed connecting to postgres://admin:topsecret@db:5432/cms with Bearer abc.def.ghi and Basic dXNlcjpwYXNz?api_key=xyz999&ok=1');
		self::assertStringNotContainsString('topsecret', $err);
		self::assertStringNotContainsString('abc.def.ghi', $err);
		self::assertStringNotContainsString('dXNlcjpwYXNz', $err);
		self::assertStringNotContainsString('xyz999', $err);
		self::assertStringContainsString('[REDACTED]', $err);

		$hyphenMsg = new class {
			/** @var array<string,string> */
			public array $headers = ['X-API-Key' => 'secret-val', 'X-Private-Key' => 'priv', 'Accept' => 'application/json'];
		};
		$hyphenRes = $redactor->redactMessage($hyphenMsg);
		self::assertIsArray($hyphenRes['data']);
		self::assertIsArray($hyphenRes['data']['headers']);
		self::assertSame('[REDACTED]', $hyphenRes['data']['headers']['X-API-Key']);
		self::assertSame('[REDACTED]', $hyphenRes['data']['headers']['X-Private-Key']);
		self::assertSame('application/json', $hyphenRes['data']['headers']['Accept']);
	}

	public function testRetryPreservesUntrustedStampAndAcksFailedEnvelope(): void
	{
		$failedTransport = new InMemoryTransport();
		$message = new \stdClass();
		$message->jobId = 42;

		$envelope = new Envelope($message, [
			new SentToFailureTransportStamp('webhooks'),
			ErrorDetailsStamp::create(new \RuntimeException('Boom')),
			TrustStamp::untrusted(),
		]);
		$sent = $failedTransport->send($envelope);
		$id = $sent->last(TransportMessageIdStamp::class)?->getId();
		self::assertNotNull($id);

		$dispatched = null;
		$bus = $this->createMock(MessageBusInterface::class);
		$bus->expects(self::once())->
			method('dispatch')->
			willReturnCallback(static function (object $arg) use (&$dispatched): Envelope {
				$dispatched = $arg;

				return Envelope::wrap($arg);
			});

		$service = new MessengerDlqService($failedTransport, $bus, new DlqPayloadRedactor());
		$res = $service->retry($id);

		self::assertTrue($res['retried']);
		self::assertInstanceOf(Envelope::class, $dispatched);
		self::assertFalse(TrustStamp::isEnvelopeTrusted($dispatched), 'Untrusted DLQ payload must remain untrusted after prepareForRedispatch.');
		self::assertNull($dispatched->last(SentToFailureTransportStamp::class));
		self::assertSame(0, $service->count());
	}

	public function testRetryRejectsMessageDecodingFailedException(): void
	{
		$failedTransport = new InMemoryTransport();
		$envelope = new Envelope(new MessageDecodingFailedException('Corrupt payload'));
		$sent = $failedTransport->send($envelope);
		$id = $sent->last(TransportMessageIdStamp::class)?->getId();
		self::assertNotNull($id);

		$bus = $this->createMock(MessageBusInterface::class);
		$bus->expects(self::never())->method('dispatch');

		$service = new MessengerDlqService($failedTransport, $bus, new DlqPayloadRedactor());

		$this->expectException(UnprocessableEntityHttpException::class);
		$service->retry($id);
	}

	public function testListFiltersBeyondLimitAndReturnsFilteredCount(): void
	{
		$failedTransport = new InMemoryTransport();
		for ($i = 0; $i < 5; ++$i) {
			$failedTransport->send(new Envelope(new \stdClass(), [new SentToFailureTransportStamp('webhooks')]));
		}
		$failedTransport->send(new Envelope(new \stdClass(), [new SentToFailureTransportStamp('ecommerce_billing')]));

		$bus = self::createStub(MessageBusInterface::class);
		$service = new MessengerDlqService($failedTransport, $bus, new DlqPayloadRedactor());

		$result = $service->list(limit: 2, transportFilter: 'ecommerce_billing');
		self::assertSame(6, $result['total']);
		self::assertSame(1, $result['filteredCount']);
		self::assertCount(1, $result['items']);
		self::assertSame('ecommerce_billing', $result['items'][0]['originalTransport']);
	}
}
