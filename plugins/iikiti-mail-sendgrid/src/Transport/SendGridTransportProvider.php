<?php

declare(strict_types=1);

namespace iikiti\Extension\MailSendGrid\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use iikiti\Extension\Communications\Transport\AbstractApiEmailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailTransportFieldDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Twilio SendGrid v3 REST API relay provider (US & EU regions).
 */
final class SendGridTransportProvider extends AbstractApiEmailTransportProvider
{
	public const string KEY = 'sendgrid';
	public const string PLUGIN_SLUG = 'iikiti-mail-sendgrid';

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'SendGrid';
	}

	public function getPluginSlug(): string
	{
		return self::PLUGIN_SLUG;
	}

	public function getDescriptor(): EmailTransportProviderDescriptor
	{
		return new EmailTransportProviderDescriptor(
			key: self::KEY,
			label: $this->getLabel(),
			description: 'Send email via Twilio SendGrid v3 API (US/EU) with multipart HTML/text, inline attachments, and ECDSA Event Webhooks.',
			pluginSlug: self::PLUGIN_SLUG,
			authType: 'api_key',
			supportsWebhooks: true,
			webhookHelp: 'Enable Signed Event Webhook in SendGrid and store the ECDSA verification public key in webhookSecrets.',
			configFields: [
				new EmailTransportFieldDescriptor('region', 'API Region', 'select', required: true, default: 'us', options: [
					['value' => 'us', 'label' => 'United States (api.sendgrid.com)'],
					['value' => 'eu', 'label' => 'European Union (api.eu.sendgrid.com)'],
				]),
				new EmailTransportFieldDescriptor('sandboxMode', 'Sandbox Mode', 'boolean', required: false, default: false),
			],
			secretFields: [
				new EmailTransportFieldDescriptor('apiKey', 'SendGrid API Key', 'password', required: true, secret: true),
				new EmailTransportFieldDescriptor('webhookSecrets', 'Event Webhook ECDSA Public Key', 'password', required: false, secret: true),
			],
		);
	}

	public function getSecretKeys(): array
	{
		return [
			'apiKey' => CommunicationsSecretStore::KEY_API_KEY,
			'webhookSecrets' => CommunicationsSecretStore::KEY_WEBHOOK_SECRETS,
		];
	}

	public function hasRequiredCredentials(EmailTransport $transport, CommunicationsSecretStore $secretStore): bool
	{
		return $secretStore->hasSecret($transport, CommunicationsSecretStore::KEY_API_KEY);
	}

	public function validateConfig(array $config): void
	{
		$region = is_string($config['region'] ?? null) ? strtolower(trim($config['region'])) : 'us';
		if (!in_array($region, ['us', 'eu'], true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported SendGrid region "%s".', $region));
		}
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		$config = $transport->getConfig();
		$this->validateConfig($config);

		$apiKey = $this->requireSecret($transport, CommunicationsSecretStore::KEY_API_KEY, 'SendGrid API Key');
		$region = is_string($config['region'] ?? null) ? strtolower(trim($config['region'])) : 'us';
		$endpoint = 'eu' === $region ? 'https://api.eu.sendgrid.com/v3/mail/send' : 'https://api.sendgrid.com/v3/mail/send';

		$to = array_map(static fn (Address $a): array => self::formatAddressObject($a), $email->getTo());
		$personalization = ['to' => $to];
		if ([] !== $email->getCc()) {
			$personalization['cc'] = array_map(static fn (Address $a): array => self::formatAddressObject($a), $email->getCc());
		}
		if ([] !== $email->getBcc()) {
			$personalization['bcc'] = array_map(static fn (Address $a): array => self::formatAddressObject($a), $email->getBcc());
		}

		// SendGrid v3 requires text/plain ordered before text/html.
		$content = [];
		$textBody = $email->getTextBody();
		if (is_string($textBody) && '' !== $textBody) {
			$content[] = ['type' => 'text/plain; charset=utf-8', 'value' => self::normalizeUtf8($textBody)];
		}
		$htmlBody = $email->getHtmlBody();
		if (is_string($htmlBody) && '' !== $htmlBody) {
			$content[] = ['type' => 'text/html; charset=utf-8', 'value' => self::normalizeUtf8($htmlBody)];
		}
		if ([] === $content) {
			$content[] = ['type' => 'text/plain; charset=utf-8', 'value' => ' '];
		}

		$fromList = $email->getFrom();
		$from = [] !== $fromList ? self::formatAddressObject($fromList[0]) : throw new \InvalidArgumentException('SendGrid requires a From address.');

		$payload = [
			'personalizations' => [$personalization],
			'from' => $from,
			'subject' => self::normalizeUtf8($email->getSubject() ?? ''),
			'content' => $content,
		];

		$replyTo = $email->getReplyTo();
		if ([] !== $replyTo) {
			$payload['reply_to'] = self::formatAddressObject($replyTo[0]);
		}

		$customHeaders = self::extractCustomHeaders($email);
		if ([] !== $customHeaders) {
			$payload['headers'] = $customHeaders;
		}

		$attachments = self::extractAttachments($email);
		if ([] !== $attachments) {
			$payload['attachments'] = array_map(static function (array $a): array {
				$entry = [
					'content' => $a['bodyBase64'],
					'type' => $a['contentType'],
					'filename' => $a['filename'],
					'disposition' => $a['disposition'],
				];
				if (null !== $a['contentId']) {
					$entry['content_id'] = $a['contentId'];
				}

				return $entry;
			}, $attachments);
		}

		if (true === ($config['sandboxMode'] ?? false)) {
			$payload['mail_settings'] = ['sandbox_mode' => ['enable' => true]];
		}

		$response = $this->sendJsonRequest('POST', $endpoint, $payload, [
			'Authorization' => 'Bearer '.$apiKey,
		]);
		$this->assertSuccessResponse($response, 'SendGrid');

		$headers = $response->getHeaders(false);
		$messageId = $headers['x-message-id'][0] ?? self::getMessageIdHeader($email);

		return new EmailTransportSendResult($messageId);
	}

	/**
	 * @return array{email: string, name?: string}
	 */
	private static function formatAddressObject(Address $address): array
	{
		$out = ['email' => $address->getAddress()];
		$name = trim(self::normalizeUtf8($address->getName()));
		if ('' !== $name) {
			$out['name'] = $name;
		}

		return $out;
	}
}
