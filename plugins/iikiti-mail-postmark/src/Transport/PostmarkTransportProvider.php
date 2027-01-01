<?php

declare(strict_types=1);

namespace iikiti\Extension\MailPostmark\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use iikiti\Extension\Communications\Transport\AbstractApiEmailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailTransportFieldDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Postmark REST API email relay provider.
 */
final class PostmarkTransportProvider extends AbstractApiEmailTransportProvider
{
	public const string KEY = 'postmark';
	public const string PLUGIN_SLUG = 'iikiti-mail-postmark';

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Postmark';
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
			description: 'Send email via Postmark API with message streams, multipart HTML/text, inline attachments, and delivery webhooks.',
			pluginSlug: self::PLUGIN_SLUG,
			authType: 'api_key',
			supportsWebhooks: true,
			webhookHelp: 'Configure HTTP Basic auth credentials on your Postmark webhook and store `user:password` in webhookSecrets.',
			configFields: [
				new EmailTransportFieldDescriptor('messageStream', 'Message Stream', 'text', required: false, default: 'outbound', help: 'Default: outbound'),
			],
			secretFields: [
				new EmailTransportFieldDescriptor('apiKey', 'Postmark Server Token', 'password', required: true, secret: true),
				new EmailTransportFieldDescriptor('webhookSecrets', 'Webhook Basic Auth (user:password)', 'password', required: false, secret: true),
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
		$stream = $config['messageStream'] ?? null;
		if (null !== $stream && '' !== $stream && (!is_string($stream) || 1 !== preg_match('/^[a-zA-Z0-9._-]+$/', trim($stream)))) {
			throw new \InvalidArgumentException('Invalid Postmark messageStream identifier.');
		}
	}

	public function prepareMessage(Email $email, EmailTransport $transport): void
	{
		$cfg = $transport->getConfig();
		$stream = is_string($cfg['messageStream'] ?? null) ? trim($cfg['messageStream']) : '';
		if ('' !== $stream && !$email->getHeaders()->has('X-PM-Message-Stream')) {
			$email->getHeaders()->addTextHeader('X-PM-Message-Stream', $stream);
		}
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		$config = $transport->getConfig();
		$this->validateConfig($config);

		$apiKey = $this->requireSecret($transport, CommunicationsSecretStore::KEY_API_KEY, 'Postmark Server Token');
		$fromList = $email->getFrom();
		$from = [] !== $fromList ? self::formatAddress($fromList[0]) : throw new \InvalidArgumentException('Postmark requires a From address.');

		$payload = [
			'From' => $from,
			'To' => implode(', ', array_map(static fn (Address $a): string => self::formatAddress($a), $email->getTo())),
			'Subject' => self::normalizeUtf8($email->getSubject() ?? ''),
			'MessageStream' => is_string($config['messageStream'] ?? null) && '' !== trim($config['messageStream']) ? trim($config['messageStream']) : 'outbound',
		];

		if ([] !== $email->getCc()) {
			$payload['Cc'] = implode(', ', array_map(static fn (Address $a): string => self::formatAddress($a), $email->getCc()));
		}
		if ([] !== $email->getBcc()) {
			$payload['Bcc'] = implode(', ', array_map(static fn (Address $a): string => self::formatAddress($a), $email->getBcc()));
		}
		if ([] !== $email->getReplyTo()) {
			$payload['ReplyTo'] = self::formatAddress($email->getReplyTo()[0]);
		}
		if (is_string($email->getTextBody()) && '' !== $email->getTextBody()) {
			$payload['TextBody'] = self::normalizeUtf8($email->getTextBody());
		}
		if (is_string($email->getHtmlBody()) && '' !== $email->getHtmlBody()) {
			$payload['HtmlBody'] = self::normalizeUtf8($email->getHtmlBody());
		}

		$headers = [];
		foreach (self::extractCustomHeaders($email) as $name => $value) {
			$headers[] = ['Name' => $name, 'Value' => $value];
		}
		if ([] !== $headers) {
			$payload['Headers'] = $headers;
		}

		$attachments = self::extractAttachments($email);
		if ([] !== $attachments) {
			$payload['Attachments'] = array_map(static function (array $a): array {
				$entry = [
					'Name' => $a['filename'],
					'Content' => $a['bodyBase64'],
					'ContentType' => $a['contentType'],
				];
				if ('inline' === $a['disposition'] && null !== $a['contentId']) {
					$entry['ContentID'] = 'cid:'.$a['contentId'];
				}

				return $entry;
			}, $attachments);
		}

		$response = $this->sendJsonRequest('POST', 'https://api.postmarkapp.com/email', $payload, [
			'X-Postmark-Server-Token' => $apiKey,
		]);
		$this->assertSuccessResponse($response, 'Postmark');

		$data = json_decode($response->getContent(false), true);
		$messageId = is_array($data) && is_string($data['MessageID'] ?? null) ? $data['MessageID'] : self::getMessageIdHeader($email);

		return new EmailTransportSendResult($messageId);
	}
}
