<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\SpamAkismet\Client\AkismetClient;
use iikiti\Extension\SpamAkismet\Spam\AkismetFormSpamLayer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

final class AkismetFormSpamLayerTest extends TestCase
{
	public function testVerifyKeyValidInvalidAndTransportFailure(): void
	{
		$client = new AkismetClient(new MockHttpClient([
			new MockResponse('valid'),
			new MockResponse('invalid', ['response_headers' => ['X-akismet-debug-help: Invalid key']]),
			static function (): MockResponse {
				throw new TransportException('Internal DNS failure 10.0.0.1');
			},
		]));

		$ok = $client->verifyKey('test-key', 'https://example.com');
		self::assertTrue($ok['valid']);
		self::assertNull($ok['debugHelp']);

		$bad = $client->verifyKey('bad-key', 'https://example.com');
		self::assertFalse($bad['valid']);
		self::assertSame('Invalid key', $bad['debugHelp']);

		$err = $client->verifyKey('test-key', 'https://example.com');
		self::assertFalse($err['valid']);
		self::assertSame('Unable to reach Akismet verification service.', $err['debugHelp']);
	}

	public function testCheckCommentHandlesSpamProTipHamAndUpstreamError(): void
	{
		$client = new AkismetClient(new MockHttpClient([
			new MockResponse('true', ['response_headers' => ['X-akismet-pro-tip: discard']]),
			new MockResponse('false'),
			new MockResponse('Service Unavailable', ['http_code' => 503]),
		]));

		$spam = $client->checkComment('key', ['blog' => 'https://example.com', 'user_ip' => '198.51.100.1']);
		self::assertTrue($spam->isSpam);
		self::assertTrue($spam->proTipDiscard);
		self::assertFalse($spam->upstreamError);

		$ham = $client->checkComment('key', ['blog' => 'https://example.com', 'user_ip' => '198.51.100.1']);
		self::assertFalse($ham->isSpam);
		self::assertFalse($ham->upstreamError);

		$err = $client->checkComment('key', ['blog' => 'https://example.com', 'user_ip' => '198.51.100.1']);
		self::assertFalse($err->isSpam);
		self::assertTrue($err->upstreamError);
	}

	public function testSubmitSpamAndHamFeedback(): void
	{
		$client = new AkismetClient(new MockHttpClient([
			new MockResponse('Thanks for making the web a better place.'),
			new MockResponse('Thanks for making the web a better place.'),
		]));

		self::assertTrue($client->submitSpam('key', ['blog' => 'https://example.com', 'user_ip' => '0.0.0.0']));
		self::assertTrue($client->submitHam('key', ['blog' => 'https://example.com', 'user_ip' => '0.0.0.0']));
	}

	public function testLayerBypassAkismetShortCircuitsWithoutDbOrHttp(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::never())->method('fetchAssociative');

		$layer = new AkismetFormSpamLayer(
			new AkismetClient(new MockHttpClient()),
			$connection,
			new DatabaseTableNameResolver($connection, 'public'),
			self::createStub(EntityManagerInterface::class),
			new \ReflectionClass(PluginActivationChecker::class)->newInstanceWithoutConstructor(),
			new \ReflectionClass(SecretsApi::class)->newInstanceWithoutConstructor(),
		);

		$ctx = new FormSpamContext(
			siteId: 1,
			formId: 2,
			formSlug: 'contact',
			formSpamConfig: ['bypassAkismet' => true],
			request: Request::create('/api/forms/submit/contact', 'POST'),
			normalizedPayload: ['message' => 'test'],
			clientIp: '198.51.100.1',
		);

		self::assertSame(FormSpamLayerResult::ACTION_PASS, $layer->evaluate($ctx)->action);
		self::assertTrue($layer->isRemote());
		self::assertSame('iikiti-spam-akismet', $layer->getPluginSlug());
	}
}
