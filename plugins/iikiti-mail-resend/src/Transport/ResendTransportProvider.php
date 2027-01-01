<?php

declare(strict_types=1);

namespace iikiti\Extension\MailResend\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use iikiti\Extension\Communications\Transport\AbstractApiEmailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailTransportFieldDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Resend REST API email relay provider.
 */
final class ResendTransportProvider extends AbstractApiEmailTransportProvider
{
	public const string KEY = 'resend';
	public const string PLUGIN_SLUG = 'iikiti-mail-resend';

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Resend';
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
			description: 'Send email via Resend API with multipart HTML/text, inline CID attachments, and Svix-signed delivery webhooks.',
			pluginSlug: self::PLUGIN_SLUG,
			authType: 'api_key',
			supportsWebhooks: true,
			webhookHelp: 'Store the Svix whsec_... signing secret in webhookSecrets.',
			secretFields: [
				new EmailTransportFieldDescriptor('apiKey', 'Resend API Key', 'password', required: true, secret: true),
				new EmailTransportFieldDescriptor('webhookSecrets', 'Svix Webhook Secret (whsec_...)', 'password', required: false, secret: true),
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
		// No required non-secret config fields.
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		$apiKey = $this->requireSecret($transport, CommunicationsSecretStore::KEY_API_KEY, 'Resend API Key');
		$fromList = $email->getFrom();
		$from = [] !== $fromList ? self::formatAddress($fromList[0]) : throw new \InvalidArgumentException('Resend requires a From address.');

		$payload = [
			'from' => $from,
			'to' => array_map(static fn (Address $a): string => self::formatAddress($a), $email->getTo()),
			'subject' => self::normalizeUtf8($email->getSubject() ?? ''),
		];

		if ([] !== $email->getCc()) {
			$payload['cc'] = array_map(static fn (Address $a): string => self::formatAddress($a), $email->getCc());
		}
		if ([] !== $email->getBcc()) {
			$payload['bcc'] = array_map(static fn (Address $a): string => self::formatAddress($a), $email->getBcc());
		}
		if ([] !== $email->getReplyTo()) {
			$payload['reply_to'] = array_map(static fn (Address $a): string => $a->getAddress(), $email->getReplyTo());
		}
		if (is_string($email->getTextBody()) && '' !== $email->getTextBody()) {
			$payload['text'] = self::normalizeUtf8($email->getTextBody());
		}
		if (is_string($email->getHtmlBody()) && '' !== $email->getHtmlBody()) {
			$payload['html'] = self::normalizeUtf8($email->getHtmlBody());
		}

		$customHeaders = self::extractCustomHeaders($email);
		if ([] !== $customHeaders) {
			$payload['headers'] = $customHeaders;
		}

		$attachments = self::extractAttachments($email);
		if ([] !== $attachments) {
			$payload['attachments'] = array_map(static function (array $a): array {
				$entry = [
					'filename' => $a['filename'],
					'content' => $a['bodyBase64'],
					'content_type' => $a['contentType'],
				];
				if ('inline' === $a['disposition'] && null !== $a['contentId']) {
					$entry['content_id'] = $a['contentId'];
				}

				return $entry;
			}, $attachments);
		}

		$response = $this->sendJsonRequest('POST', 'https://api.resend.com/emails', $payload, [
			'Authorization' => 'Bearer '.$apiKey,
		]);
		$this->assertSuccessResponse($response, 'Resend');

		$data = json_decode($response->getContent(false), true);
		$messageId = is_array($data) && is_string($data['id'] ?? null) ? $data['id'] : self::getMessageIdHeader($email);

		return new EmailTransportSendResult($messageId);
	}
}
