<?php

declare(strict_types=1);

namespace iikiti\Extension\MailMailgun\Transport;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use iikiti\Extension\Communications\Transport\AbstractApiEmailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailTransportFieldDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

/**
 * Mailgun v3 messages.mime relay provider (US & EU regions) with full MIME/UTF-8/attachment fidelity.
 */
final class MailgunTransportProvider extends AbstractApiEmailTransportProvider
{
	public const string KEY = 'mailgun';
	public const string PLUGIN_SLUG = 'iikiti-mail-mailgun';

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Mailgun';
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
			description: 'Send email via Mailgun v3 MIME API (US/EU) with full attachment/UTF-8 fidelity and HMAC webhooks.',
			pluginSlug: self::PLUGIN_SLUG,
			authType: 'api_key',
			supportsWebhooks: true,
			webhookHelp: 'Configure Mailgun webhooks and store the HTTP webhook signing key in webhookSecrets.',
			configFields: [
				new EmailTransportFieldDescriptor('domain', 'Sending Domain', 'text', required: true, help: 'e.g. mg.example.com'),
				new EmailTransportFieldDescriptor('region', 'API Region', 'select', required: true, default: 'us', options: [
					['value' => 'us', 'label' => 'United States (api.mailgun.net)'],
					['value' => 'eu', 'label' => 'European Union (api.eu.mailgun.net)'],
				]),
			],
			secretFields: [
				new EmailTransportFieldDescriptor('apiKey', 'Mailgun API Key', 'password', required: true, secret: true),
				new EmailTransportFieldDescriptor('webhookSecrets', 'Webhook Signing Key', 'password', required: false, secret: true),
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
		$domain = is_string($config['domain'] ?? null) ? trim($config['domain']) : '';
		if ('' === $domain || !UriHelper::isValidHost($domain)) {
			throw new \InvalidArgumentException('A valid Mailgun sending domain is required.');
		}
		$region = is_string($config['region'] ?? null) ? strtolower(trim($config['region'])) : 'us';
		if (!in_array($region, ['us', 'eu'], true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported Mailgun region "%s".', $region));
		}
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		$config = $transport->getConfig();
		$this->validateConfig($config);

		$apiKey = $this->requireSecret($transport, CommunicationsSecretStore::KEY_API_KEY, 'Mailgun API Key');
		$domain = trim((string) $config['domain']);
		$region = is_string($config['region'] ?? null) ? strtolower(trim($config['region'])) : 'us';
		$host = 'eu' === $region ? 'api.eu.mailgun.net' : 'api.mailgun.net';
		$url = sprintf('https://%s/v3/%s/messages.mime', $host, rawurlencode($domain));

		$recipients = array_map(
			static fn (Address $a): string => $a->getAddress(),
			[...$email->getTo(), ...$email->getCc(), ...$email->getBcc()],
		);

		$formData = new FormDataPart([
			'to' => implode(',', $recipients),
			'message' => new DataPart($email->toString(), 'message.mime', 'message/rfc822'),
		]);

		$response = $this->sendRawRequest('POST', $url, [
			'auth_basic' => 'api:'.$apiKey,
			'headers' => $formData->getPreparedHeaders()->toArray(),
			'body' => $formData->bodyToString(),
		]);
		$this->assertSuccessResponse($response, 'Mailgun');

		$data = json_decode($response->getContent(false), true);
		$id = is_array($data) && is_string($data['id'] ?? null) ? trim($data['id'], '<>') : self::getMessageIdHeader($email);

		return new EmailTransportSendResult($id);
	}
}
