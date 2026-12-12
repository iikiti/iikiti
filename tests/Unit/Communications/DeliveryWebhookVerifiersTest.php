<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Communications;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Webhook\DeliveryWebhookEvent;
use iikiti\Extension\Communications\Webhook\PostmarkWebhookVerifier;
use iikiti\Extension\Communications\Webhook\ResendWebhookVerifier;
use iikiti\Extension\Communications\Webhook\SesSnsWebhookVerifier;
use iikiti\Extension\Communications\Webhook\WebhookVerificationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;

final class DeliveryWebhookVerifiersTest extends TestCase
{
	public function testPostmarkVerifierAcceptsRotatedSecretAndParsesHardBounce(): void
	{
		$verifier = new PostmarkWebhookVerifier();
		$transport = new EmailTransport()->setProvider(EmailTransport::PROVIDER_POSTMARK);
		$body = json_encode([
			'RecordType' => 'Bounce',
			'ID' => 9991,
			'MessageID' => 'pm-msg-1',
			'Type' => 'HardBounce',
			'Email' => 'bounced@example.com',
		], JSON_THROW_ON_ERROR);

		$request = Request::create('/api/communications/webhooks/1', 'POST', [], [], [], [
			'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('user:new-secret'),
		], $body);

		$event = $verifier->verifyAndParse($request, $transport, ['user:old-secret', 'user:new-secret']);
		self::assertSame('Bounce:9991', $event->providerEventId);
		self::assertSame(DeliveryWebhookEvent::TYPE_BOUNCE_HARD, $event->eventType);
		self::assertSame('pm-msg-1', $event->providerMessageId);
		self::assertSame('bounced@example.com', $event->recipientEmail);
	}

	public function testResendSvixVerifierValidatesSignatureAndReplayWindow(): void
	{
		$verifier = new ResendWebhookVerifier();
		$transport = new EmailTransport()->setProvider(EmailTransport::PROVIDER_RESEND);
		$rawSecret = 'super-secret-bytes';
		$whsec = 'whsec_'.base64_encode($rawSecret);
		$svixId = 'msg_12345';
		$ts = 1_700_000_000;
		$body = json_encode([
			'type' => 'email.complained',
			'data' => ['email_id' => 're_99', 'to' => ['spam@example.com']],
		], JSON_THROW_ON_ERROR);
		$sig = 'v1,'.base64_encode(hash_hmac('sha256', $svixId.'.'.$ts.'.'.$body, $rawSecret, true));

		$request = Request::create('/api/communications/webhooks/2', 'POST', [], [], [], [
			'HTTP_SVIX_ID' => $svixId,
			'HTTP_SVIX_TIMESTAMP' => (string) $ts,
			'HTTP_SVIX_SIGNATURE' => $sig,
		], $body);

		$event = $verifier->verifyAndParse($request, $transport, [$whsec], $ts + 10);
		self::assertSame($svixId, $event->providerEventId);
		self::assertSame(DeliveryWebhookEvent::TYPE_COMPLAINT, $event->eventType);
		self::assertSame('re_99', $event->providerMessageId);

		// Outside replay window -> rejected
		$this->expectException(WebhookVerificationException::class);
		$verifier->verifyAndParse($request, $transport, [$whsec], $ts + 301);
	}

	public function testSesSnsVerifierRejectsNonAwsCertHost(): void
	{
		$verifier = new SesSnsWebhookVerifier(new MockHttpClient());
		$transport = new EmailTransport()->
			setProvider(EmailTransport::PROVIDER_SES)->
			setConfig(['snsTopicArn' => 'arn:aws:sns:us-east-1:123:ses-events']);

		$body = json_encode([
			'Type' => 'Notification',
			'Timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
			'TopicArn' => 'arn:aws:sns:us-east-1:123:ses-events',
			'SigningCertURL' => 'https://evil.example.com/cert.pem',
			'SignatureVersion' => '2',
			'Signature' => base64_encode('fake'),
		], JSON_THROW_ON_ERROR);

		$request = Request::create('/api/communications/webhooks/3', 'POST', [], [], [], [], $body);

		$this->expectException(WebhookVerificationException::class);
		$this->expectExceptionMessage('Invalid SNS SigningCertURL.');
		$verifier->verifyAndParse($request, $transport, []);
	}
}
