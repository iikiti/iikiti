<?php

declare(strict_types=1);

namespace iikiti\Extension\MailSes\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use iikiti\Extension\Communications\Transport\AbstractApiEmailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailTransportFieldDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use Symfony\Component\Mime\Email;

/**
 * Amazon SES v2 relay provider using raw RFC 2822 MIME + AWS SigV4 (zero AWS SDK dependency).
 */
final class SesTransportProvider extends AbstractApiEmailTransportProvider
{
	public const string KEY = 'ses';
	public const string PLUGIN_SLUG = 'iikiti-mail-ses';

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Amazon SES';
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
			description: 'Send email via Amazon SES v2 API (SigV4) with full MIME/UTF-8/attachment fidelity and SNS webhooks.',
			pluginSlug: self::PLUGIN_SLUG,
			authType: 'aws_sigv4',
			supportsWebhooks: true,
			webhookHelp: 'Subscribe an AWS SNS topic to the webhook URL above and set snsTopicArn below.',
			configFields: [
				new EmailTransportFieldDescriptor('region', 'AWS Region', 'text', required: true, default: 'us-east-1', help: 'e.g. us-east-1, eu-west-1'),
				new EmailTransportFieldDescriptor('configurationSet', 'SES Configuration Set', 'text', required: false),
				new EmailTransportFieldDescriptor('snsTopicArn', 'SNS Topic ARN (for webhooks)', 'text', required: false),
			],
			secretFields: [
				new EmailTransportFieldDescriptor('awsAccessKeyId', 'AWS Access Key ID', 'password', required: true, secret: true),
				new EmailTransportFieldDescriptor('awsSecretAccessKey', 'AWS Secret Access Key', 'password', required: true, secret: true),
			],
		);
	}

	public function getSecretKeys(): array
	{
		return [
			'awsAccessKeyId' => CommunicationsSecretStore::KEY_AWS_ACCESS_KEY_ID,
			'awsSecretAccessKey' => CommunicationsSecretStore::KEY_AWS_SECRET_ACCESS_KEY,
			'webhookSecrets' => CommunicationsSecretStore::KEY_WEBHOOK_SECRETS,
		];
	}

	public function hasRequiredCredentials(EmailTransport $transport, CommunicationsSecretStore $secretStore): bool
	{
		return $secretStore->hasSecret($transport, CommunicationsSecretStore::KEY_AWS_ACCESS_KEY_ID) &&
			$secretStore->hasSecret($transport, CommunicationsSecretStore::KEY_AWS_SECRET_ACCESS_KEY);
	}

	public function validateConfig(array $config): void
	{
		$region = is_string($config['region'] ?? null) && '' !== trim($config['region']) ? trim($config['region']) : 'us-east-1';
		if (1 !== preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/', $region)) {
			throw new \InvalidArgumentException(sprintf('Invalid AWS SES region "%s".', $region));
		}
	}

	public function prepareMessage(Email $email, EmailTransport $transport): void
	{
		$cfg = $transport->getConfig();
		$configSet = is_string($cfg['configurationSet'] ?? null) ? trim($cfg['configurationSet']) : '';
		if ('' !== $configSet && !$email->getHeaders()->has('X-SES-CONFIGURATION-SET')) {
			$email->getHeaders()->addTextHeader('X-SES-CONFIGURATION-SET', $configSet);
		}
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		$config = $transport->getConfig();
		$this->validateConfig($config);

		$region = is_string($config['region'] ?? null) && '' !== trim($config['region']) ? trim($config['region']) : 'us-east-1';
		$accessKey = $this->requireSecret($transport, CommunicationsSecretStore::KEY_AWS_ACCESS_KEY_ID, 'AWS Access Key ID');
		$secretKey = $this->requireSecret($transport, CommunicationsSecretStore::KEY_AWS_SECRET_ACCESS_KEY, 'AWS Secret Access Key');

		$this->prepareMessage($email, $transport);

		$destination = [];
		if ([] !== $email->getTo()) {
			$destination['ToAddresses'] = array_map(static fn (\Symfony\Component\Mime\Address $a): string => $a->getAddress(), $email->getTo());
		}
		if ([] !== $email->getCc()) {
			$destination['CcAddresses'] = array_map(static fn (\Symfony\Component\Mime\Address $a): string => $a->getAddress(), $email->getCc());
		}
		if ([] !== $email->getBcc()) {
			$destination['BccAddresses'] = array_map(static fn (\Symfony\Component\Mime\Address $a): string => $a->getAddress(), $email->getBcc());
		}

		$payload = [
			'Destination' => $destination,
			'Content' => [
				'Raw' => [
					'Data' => base64_encode($email->toString()),
				],
			],
		];
		$configSet = is_string($config['configurationSet'] ?? null) ? trim($config['configurationSet']) : '';
		if ('' !== $configSet) {
			$payload['ConfigurationSetName'] = $configSet;
		}

		$host = sprintf('email.%s.amazonaws.com', $region);
		$path = '/v2/email/outbound-emails';
		$body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		$headers = AwsSigV4Signer::sign(
			method: 'POST',
			host: $host,
			path: $path,
			region: $region,
			service: 'ses',
			body: $body,
			accessKeyId: $accessKey,
			secretAccessKey: $secretKey,
			headers: ['Content-Type' => 'application/json; charset=utf-8'],
		);

		$response = $this->sendRawRequest('POST', sprintf('https://%s%s', $host, $path), [
			'headers' => $headers,
			'body' => $body,
		]);
		$this->assertSuccessResponse($response, 'Amazon SES');

		$data = json_decode($response->getContent(false), true);
		$messageId = is_array($data) && is_string($data['MessageId'] ?? null) ? $data['MessageId'] : self::getMessageIdHeader($email);

		return new EmailTransportSendResult($messageId);
	}
}
