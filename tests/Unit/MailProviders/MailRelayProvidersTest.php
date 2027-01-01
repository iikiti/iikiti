<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\MailProviders;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderRegistry;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\SecretSiteKey;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\CMS\Secrets\SiteMasterKeyManager;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use iikiti\Extension\Communications\Service\CommunicationsSettings;
use iikiti\Extension\Communications\Transport\AbstractSmtpPresetTransportProvider;
use iikiti\Extension\Communications\Transport\Builtin\SmtpTransportProvider;
use iikiti\Extension\Communications\Transport\Builtin\SystemMailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailHttpClientFactory;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use iikiti\Extension\Communications\Transport\SmtpConnectionConfig;
use iikiti\Extension\MailGoogleWorkspace\Transport\GoogleWorkspaceTransportProvider;
use iikiti\Extension\MailMailgun\Transport\MailgunTransportProvider;
use iikiti\Extension\MailMailgun\Webhook\MailgunWebhookVerifier;
use iikiti\Extension\MailMicrosoft365\Transport\Microsoft365TransportProvider;
use iikiti\Extension\MailPostmark\Transport\PostmarkTransportProvider;
use iikiti\Extension\MailResend\Transport\ResendTransportProvider;
use iikiti\Extension\MailSendGrid\Transport\SendGridTransportProvider;
use iikiti\Extension\MailSendGrid\Webhook\SendGridWebhookVerifier;
use iikiti\Extension\MailSes\Transport\AwsSigV4Signer;
use iikiti\Extension\MailSes\Transport\SesTransportProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class MailRelayProvidersTest extends TestCase
{
	private function makeRichEmail(): Email
	{
		return new Email()->
			from(new Address('sender@example.com', 'Séndér 世界'))->
			to(new Address('user@example.com', 'Úser 🚀'))->
			subject('Héllo 世界 🚀')->
			text('Plain text Héllo 世界 🚀', 'utf-8')->
			html('<p>HTML Héllo 世界 🚀 <img src="cid:logo-1" /></p>', 'utf-8')->
			attach('%PDF-1.4 test', 'résumé.pdf', 'application/pdf')->
			embed("\x89PNG\r\n\x1a\n", 'logo-1', 'image/png');
	}

	private function makeSecretsApi(): SecretsApi
	{
		$key = str_repeat("\x42", SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
		$keyring = new SecretsKeyring(['k1' => base64_encode($key)], 'k1');
		$keysByScope = [];

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('persist')->willReturnCallback(function (object $entity) use (&$keysByScope): void {
			if ($entity instanceof SecretSiteKey) {
				$keysByScope[$entity->getScopeKey()] = $entity;
			}
		});
		$em->method('find')->willReturnCallback(function (string $class, mixed $id) use (&$keysByScope): ?object {
			if (SecretSiteKey::class === $class && is_string($id)) {
				return $keysByScope[$id] ?? null;
			}

			return null;
		});

		return new SecretsApi(new SiteMasterKeyManager($em, $keyring));
	}

	private function setObjectId(DbObject $object, int $id): void
	{
		$prop = new \ReflectionProperty(DbObject::class, 'id');
		$prop->setValue($object, $id);
	}

	/**
	 * @param array<string, mixed> $secrets
	 */
	private function makeTransportWithSecrets(string $provider, array $config, array $secrets, int $siteId = 0): array
	{
		$secretsApi = $this->makeSecretsApi();
		$secretStore = new CommunicationsSecretStore($secretsApi);
		$transport = new EmailTransport()->setProvider($provider)->setConfig($config);
		$transport->setSiteId($siteId);
		$this->setObjectId($transport, 100);
		foreach ($secrets as $k => $v) {
			$secretStore->setSecret($transport, $k, $v);
		}

		return [$transport, $secretStore, $secretsApi];
	}

	private function makeDefaultSettings(): CommunicationsSettings
	{
		// Uninitialized readonly SettingsManager causes read() to throw internally and fail closed to false defaults.
		$ref = new \ReflectionClass(SettingsManager::class);
		/** @var SettingsManager $settingsMgr */
		$settingsMgr = $ref->newInstanceWithoutConstructor();

		return new CommunicationsSettings($settingsMgr);
	}

	public function testSmtpProviderBlocksPrivateHostsAndSystemProviderEnforcesAllowLocalSendmail(): void
	{
		$settings = $this->makeDefaultSettings();
		$secretStore = new CommunicationsSecretStore($this->makeSecretsApi());

		$smtp = new SmtpTransportProvider($secretStore, $settings);
		try {
			$smtp->validateConfig(['host' => '127.0.0.1', 'port' => 25, 'encryption' => 'none', 'authMode' => 'none']);
			self::fail('Expected private SMTP host to be rejected.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('Private or loopback', $e->getMessage());
		}

		$system = new SystemMailTransportProvider($settings, 'null://null', 'prod');
		try {
			$system->validateConfig(['mode' => 'sendmail', 'sendmailBinary' => '/bin/sh -c evil']);
			self::fail('Expected arbitrary sendmail binary to be rejected.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('Disallowed sendmail binary', $e->getMessage());
		}

		$this->expectException(\InvalidArgumentException::class);
		$system->validateConfig(['mode' => 'sendmail', 'sendmailBinary' => '/usr/sbin/sendmail -bs']);
	}

	public function testAbstractSmtpPresetDelegatesToSmtpTransportProvider(): void
	{
		$captured = null;
		$smtp = $this->createMock(SmtpTransportProvider::class);
		$smtp->expects(self::once())->method('sendWithConfig')->willReturnCallback(function (Email $email, SmtpConnectionConfig $cfg) use (&$captured): EmailTransportSendResult {
			$captured = $cfg;

			return new EmailTransportSendResult('preset-msg-1');
		});

		$preset = new class($smtp) extends AbstractSmtpPresetTransportProvider {
			public function getKey(): string
			{
				return 'custom_smtp_preset';
			}

			public function getLabel(): string
			{
				return 'Custom Preset';
			}

			public function getPluginSlug(): ?string
			{
				return 'custom-preset';
			}

			public function getDescriptor(): EmailTransportProviderDescriptor
			{
				return new EmailTransportProviderDescriptor('custom_smtp_preset', 'Custom', '', 'custom-preset', 'smtp');
			}

			protected function buildSmtpConfig(EmailTransport $transport): SmtpConnectionConfig
			{
				return $this->buildSmtpConfigFromArray($transport->getConfig());
			}

			protected function buildSmtpConfigFromArray(array $config): SmtpConnectionConfig
			{
				return new SmtpConnectionConfig('smtp.preset.example', 587, 'starttls', 'login', 'alice', 'secret');
			}
		};

		$result = $preset->send($this->makeRichEmail(), new EmailTransport());
		self::assertSame('preset-msg-1', $result->providerMessageId);
		self::assertInstanceOf(SmtpConnectionConfig::class, $captured);
		self::assertSame('smtp.preset.example', $captured->host);
	}

	public function testSesProviderSignsWithSigV4AndSendsRawMime(): void
	{
		$seenUrl = null;
		$seenHeaders = [];
		$seenBody = '';
		$http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seenUrl, &$seenHeaders, &$seenBody): MockResponse {
			$seenUrl = $url;
			$seenHeaders = $options['headers'] ?? [];
			$seenBody = (string) ($options['body'] ?? '');

			return new MockResponse(json_encode(['MessageId' => 'ses-123'], JSON_THROW_ON_ERROR));
		});

		[$transport, $secretStore] = $this->makeTransportWithSecrets(
			'ses',
			['region' => 'eu-west-1', 'configurationSet' => 'transactional'],
			[
				CommunicationsSecretStore::KEY_AWS_ACCESS_KEY_ID => 'AKIAEXAMPLE',
				CommunicationsSecretStore::KEY_AWS_SECRET_ACCESS_KEY => 'SECRETEXAMPLE',
			],
		);

		$provider = new SesTransportProvider(new EmailHttpClientFactory($http), $secretStore);
		$result = $provider->send($this->makeRichEmail(), $transport);

		self::assertSame('ses-123', $result->providerMessageId);
		self::assertSame('https://email.eu-west-1.amazonaws.com/v2/email/outbound-emails', $seenUrl);
		$decoded = json_decode($seenBody, true, 16, JSON_THROW_ON_ERROR);
		self::assertSame('transactional', $decoded['ConfigurationSetName']);
		self::assertNotEmpty($decoded['Content']['Raw']['Data']);
		self::assertStringContainsString('AWS4-HMAC-SHA256', implode("\n", $seenHeaders));

		$sigHeaders = AwsSigV4Signer::sign('POST', 'email.us-east-1.amazonaws.com', '/v2/email/outbound-emails', 'us-east-1', 'ses', '{}', 'AKIA', 'SECRET');
		self::assertArrayHasKey('Authorization', $sigHeaders);
	}

	public function testSendGridOrdersTextBeforeHtmlSupportsInlineAttachmentsAndBatchWebhook(): void
	{
		$seenUrl = null;
		$seenBody = '';
		$http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seenUrl, &$seenBody): MockResponse {
			$seenUrl = $url;
			$seenBody = (string) ($options['body'] ?? '');

			return new MockResponse('', ['http_code' => 202, 'response_headers' => ['x-message-id: sg-999']]);
		});

		[$transport, $secretStore] = $this->makeTransportWithSecrets(
			'sendgrid',
			['region' => 'eu'],
			[CommunicationsSecretStore::KEY_API_KEY => 'SG.test'],
		);

		$provider = new SendGridTransportProvider(new EmailHttpClientFactory($http), $secretStore);
		$result = $provider->send($this->makeRichEmail(), $transport);

		self::assertSame('sg-999', $result->providerMessageId);
		self::assertSame('https://api.eu.sendgrid.com/v3/mail/send', $seenUrl);
		$decoded = json_decode($seenBody, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame('text/plain; charset=utf-8', $decoded['content'][0]['type']);
		self::assertSame('text/html; charset=utf-8', $decoded['content'][1]['type']);
		self::assertSame('Héllo 世界 🚀', $decoded['subject']);
		self::assertCount(2, $decoded['attachments']);
		self::assertSame('inline', $decoded['attachments'][1]['disposition']);
		self::assertSame('logo-1', $decoded['attachments'][1]['content_id']);

		// ECDSA batch webhook verification
		$keyPair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		self::assertNotFalse($keyPair);
		$pubPem = openssl_pkey_get_details($keyPair)['key'];
		$ts = '1700000000';
		$rawBody = json_encode([
			['event' => 'bounce', 'sg_event_id' => 'ev-1', 'sg_message_id' => 'sg-999.filter', 'email' => 'a@example.com', 'timestamp' => 1700000000],
			['event' => 'delivered', 'sg_event_id' => 'ev-2', 'sg_message_id' => 'sg-1000.filter', 'email' => 'b@example.com', 'timestamp' => 1700000000],
		], JSON_THROW_ON_ERROR);
		openssl_sign($ts.$rawBody, $sigBin, $keyPair, OPENSSL_ALGO_SHA256);

		$request = Request::create('/api/communications/webhooks/1', 'POST', [], [], [], [
			'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE' => base64_encode($sigBin),
			'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP' => $ts,
		], $rawBody);

		$events = new SendGridWebhookVerifier()->verifyAndParseBatch($request, $transport, [$pubPem], 1700000010);
		self::assertCount(2, $events);
		self::assertSame('ev-1', $events[0]->providerEventId);
		self::assertSame('ev-2', $events[1]->providerEventId);
	}

	public function testMailgunSendsMimeAndVerifiesHmacWebhook(): void
	{
		$seenUrl = null;
		$http = new MockHttpClient(function (string $method, string $url) use (&$seenUrl): MockResponse {
			$seenUrl = $url;

			return new MockResponse(json_encode(['id' => '<mg-123@mg.example.com>'], JSON_THROW_ON_ERROR));
		});

		[$transport, $secretStore] = $this->makeTransportWithSecrets(
			'mailgun',
			['domain' => 'mg.example.com', 'region' => 'eu'],
			[CommunicationsSecretStore::KEY_API_KEY => 'key-test'],
		);

		$provider = new MailgunTransportProvider(new EmailHttpClientFactory($http), $secretStore);
		$result = $provider->send($this->makeRichEmail(), $transport);
		self::assertSame('mg-123@mg.example.com', $result->providerMessageId);
		self::assertSame('https://api.eu.mailgun.net/v3/mg.example.com/messages.mime', $seenUrl);

		$ts = '1700000000';
		$token = 'abc123token';
		$secret = 'mg-signing-key';
		$body = json_encode([
			'signature' => [
				'timestamp' => $ts,
				'token' => $token,
				'signature' => hash_hmac('sha256', $ts.$token, $secret),
			],
			'event-data' => [
				'id' => 'evt-mg-1',
				'event' => 'failed',
				'severity' => 'permanent',
				'recipient' => 'bounced@example.com',
				'message' => ['headers' => ['message-id' => '<mg-123@mg.example.com>']],
			],
		], JSON_THROW_ON_ERROR);
		$req = Request::create('/api/communications/webhooks/2', 'POST', [], [], [], [], $body);
		$event = new MailgunWebhookVerifier()->verifyAndParse($req, $transport, [$secret], 1700000005);
		self::assertSame('mg:'.$token, $event->providerEventId);
		self::assertSame('bounce_hard', $event->eventType);
	}

	public function testPostmarkAndResendMapUtf8AndInlineAttachments(): void
	{
		$pmBody = '';
		$pmHttp = new MockHttpClient(function (string $method, string $url, array $options) use (&$pmBody): MockResponse {
			$pmBody = (string) ($options['body'] ?? '');

			return new MockResponse(json_encode(['MessageID' => 'pm-42'], JSON_THROW_ON_ERROR));
		});
		[$pmTransport, $pmStore] = $this->makeTransportWithSecrets('postmark', ['messageStream' => 'broadcast'], [CommunicationsSecretStore::KEY_API_KEY => 'pm-token']);
		$pm = new PostmarkTransportProvider(new EmailHttpClientFactory($pmHttp), $pmStore);
		$pmRes = $pm->send($this->makeRichEmail(), $pmTransport);
		self::assertSame('pm-42', $pmRes->providerMessageId);
		$pmJson = json_decode($pmBody, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame('broadcast', $pmJson['MessageStream']);
		self::assertSame('cid:logo-1', $pmJson['Attachments'][1]['ContentID']);

		$reBody = '';
		$reHttp = new MockHttpClient(function (string $method, string $url, array $options) use (&$reBody): MockResponse {
			$reBody = (string) ($options['body'] ?? '');

			return new MockResponse(json_encode(['id' => 're-42'], JSON_THROW_ON_ERROR));
		});
		[$reTransport, $reStore] = $this->makeTransportWithSecrets('resend', [], [CommunicationsSecretStore::KEY_API_KEY => 're_key']);
		$re = new ResendTransportProvider(new EmailHttpClientFactory($reHttp), $reStore);
		$reRes = $re->send($this->makeRichEmail(), $reTransport);
		self::assertSame('re-42', $reRes->providerMessageId);
		$reJson = json_decode($reBody, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame('Héllo 世界 🚀', $reJson['subject']);
		self::assertSame('logo-1', $reJson['attachments'][1]['content_id']);
	}

	public function testMicrosoft365UsesRawMimeForMultipartAndGoogleWorkspaceSendsBase64UrlMime(): void
	{
		$secretsApi = $this->makeSecretsApi();
		$secretStore = new CommunicationsSecretStore($secretsApi);

		$m365Account = new ConnectedAccount()->setProvider('microsoft_365')->setLabel('M365 Account');
		$this->setObjectId($m365Account, 10);
		$m365Account->setTokenExpiresAt(new \DateTimeImmutable('+1 hour', new \DateTimeZone('UTC')));
		$secretsApi->set($m365Account, ConnectedAccount::SECRET_ACCESS_TOKEN, 'oauth-m365-token');

		$gwAccount = new ConnectedAccount()->setProvider('google_workspace')->setLabel('GW Account');
		$this->setObjectId($gwAccount, 11);
		$gwAccount->setTokenExpiresAt(new \DateTimeImmutable('+1 hour', new \DateTimeZone('UTC')));
		$secretsApi->set($gwAccount, ConnectedAccount::SECRET_ACCESS_TOKEN, 'oauth-gw-token');

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('find')->willReturnCallback(static fn (string $class, mixed $id): ?object => match ($id) {
			10 => $m365Account,
			11 => $gwAccount,
			default => null,
		});

		$conn = $this->createStub(Connection::class);
		$conn->method('fetchOne')->willReturn(1);
		$conn->method('getParams')->willReturn(['dbname' => 'root_test']);
		$tableNames = new DatabaseTableNameResolver($conn);

		$tokenMgr = new ConnectedAccountTokenManager(
			$secretsApi,
			$em,
			new ConnectedAccountProviderRegistry([]),
			new LockFactory(new InMemoryStore()),
		);

		$m365Headers = [];
		$m365Http = new MockHttpClient(function (string $method, string $url, array $options) use (&$m365Headers): MockResponse {
			$m365Headers = $options['headers'] ?? [];

			return new MockResponse('', ['http_code' => 202]);
		});
		$m365 = new Microsoft365TransportProvider(new EmailHttpClientFactory($m365Http), $secretStore, $em, $tokenMgr, $conn, $tableNames);
		$m365Transport = new EmailTransport()->setProvider('microsoft_365')->setConfig(['connectedAccountId' => 10]);
		$m365Transport->setSiteId(1);
		$m365->send($this->makeRichEmail(), $m365Transport);
		self::assertContains('Content-Type: text/plain', $m365Headers);

		$gwBody = '';
		$gwHttp = new MockHttpClient(function (string $method, string $url, array $options) use (&$gwBody): MockResponse {
			$gwBody = (string) ($options['body'] ?? '');

			return new MockResponse(json_encode(['id' => 'gw-msg-1'], JSON_THROW_ON_ERROR));
		});
		$gw = new GoogleWorkspaceTransportProvider(new EmailHttpClientFactory($gwHttp), $secretStore, $em, $tokenMgr, $conn, $tableNames);
		$gwTransport = new EmailTransport()->setProvider('google_workspace')->setConfig(['connectedAccountId' => 11]);
		$gwTransport->setSiteId(1);
		$gwRes = $gw->send($this->makeRichEmail(), $gwTransport);
		self::assertSame('gw-msg-1', $gwRes->providerMessageId);
		$gwDecoded = json_decode($gwBody, true, 16, JSON_THROW_ON_ERROR);
		self::assertNotEmpty($gwDecoded['raw']);
	}

	public function testSmtpIpv4MappedIpv6AndNat64AreBlocked(): void
	{
		self::assertTrue(SmtpTransportProvider::isPrivateOrReservedIp('::ffff:127.0.0.1'));
		self::assertTrue(SmtpTransportProvider::isPrivateOrReservedIp('::ffff:7f00:1'));
		self::assertTrue(SmtpTransportProvider::isPrivateOrReservedIp('0:0:0:0:0:ffff:10.0.0.1'));
		self::assertTrue(SmtpTransportProvider::isPrivateOrReservedIp('64:ff9b::127.0.0.1'));
		self::assertTrue(SmtpTransportProvider::isPrivateOrReservedIp('100.64.0.1'));
		self::assertFalse(SmtpTransportProvider::isPrivateOrReservedIp('8.8.8.8'));
	}

	public function testSesIncludesBccDestinationAndMailgunUsesTokenAsEventId(): void
	{
		$seenBody = '';
		$http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seenBody): MockResponse {
			$seenBody = (string) ($options['body'] ?? '');

			return new MockResponse(json_encode(['MessageId' => 'ses-bcc-1'], JSON_THROW_ON_ERROR));
		});
		[$transport, $secretStore] = $this->makeTransportWithSecrets(
			'ses',
			['region' => 'us-east-1'],
			[
				CommunicationsSecretStore::KEY_AWS_ACCESS_KEY_ID => 'AKIAEXAMPLE',
				CommunicationsSecretStore::KEY_AWS_SECRET_ACCESS_KEY => 'SECRETEXAMPLE',
			],
		);
		$email = $this->makeRichEmail()->bcc('hidden@example.com');
		new SesTransportProvider(new EmailHttpClientFactory($http), $secretStore)->send($email, $transport);
		$decoded = json_decode($seenBody, true, 16, JSON_THROW_ON_ERROR);
		self::assertSame(['hidden@example.com'], $decoded['Destination']['BccAddresses']);

		$ts = '1700000000';
		$token = 'single-use-tok';
		$secret = 'mg-key';
		$body = json_encode([
			'signature' => [
				'timestamp' => $ts,
				'token' => $token,
				'signature' => hash_hmac('sha256', $ts.$token, $secret),
			],
			'event-data' => [
				'id' => 'unsigned-attacker-id',
				'event' => 'complained',
				'recipient' => 'victim@example.com',
			],
		], JSON_THROW_ON_ERROR);
		$req = Request::create('/api/communications/webhooks/2', 'POST', [], [], [], [], $body);
		$event = new MailgunWebhookVerifier()->verifyAndParse($req, $transport, [$secret], 1700000005);
		self::assertSame('mg:'.$token, $event->providerEventId);

		// Validly signed non-actionable event returns empty batch (202 ignored, not 401).
		$ignoredBody = json_encode([
			'signature' => [
				'timestamp' => $ts,
				'token' => 'tok-open',
				'signature' => hash_hmac('sha256', $ts.'tok-open', $secret),
			],
			'event-data' => ['id' => 'ev-open', 'event' => 'opened'],
		], JSON_THROW_ON_ERROR);
		$ignoredReq = Request::create('/api/communications/webhooks/2', 'POST', [], [], [], [], $ignoredBody);
		self::assertSame([], new MailgunWebhookVerifier()->verifyAndParseBatch($ignoredReq, $transport, [$secret], 1700000005));
	}

	public function testOAuthProvidersRejectMissingSiteLinkAndInvalidMailboxConfig(): void
	{
		$secretsApi = $this->makeSecretsApi();
		$secretStore = new CommunicationsSecretStore($secretsApi);
		$gwAccount = new ConnectedAccount()->setProvider('google_workspace')->setLabel('GW Account');
		$this->setObjectId($gwAccount, 20);
		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('find')->willReturn($gwAccount);
		$conn = $this->createStub(Connection::class);
		$conn->method('fetchOne')->willReturn(false);
		$conn->method('getParams')->willReturn(['dbname' => 'root_test']);
		$tokenMgr = new ConnectedAccountTokenManager($secretsApi, $em, new ConnectedAccountProviderRegistry([]), new LockFactory(new InMemoryStore()));

		$gw = new GoogleWorkspaceTransportProvider(new EmailHttpClientFactory(new MockHttpClient()), $secretStore, $em, $tokenMgr, $conn, new DatabaseTableNameResolver($conn));

		try {
			$gw->validateConfig(['connectedAccountId' => 20, 'delegatedFrom' => 'not-an-email']);
			self::fail('Expected invalid delegatedFrom to throw.');
		} catch (\InvalidArgumentException) {
			self::addToAssertionCount(1);
		}

		$transport = new EmailTransport()->setProvider('google_workspace')->setConfig(['connectedAccountId' => 20]);
		$transport->setSiteId(99);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('not authorized for site #99');
		$gw->send($this->makeRichEmail(), $transport);
	}
}
