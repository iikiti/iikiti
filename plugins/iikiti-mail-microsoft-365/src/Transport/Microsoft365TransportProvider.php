<?php

declare(strict_types=1);

namespace iikiti\Extension\MailMicrosoft365\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Transport\AbstractOAuthEmailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailTransportFieldDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use iikiti\Extension\MailMicrosoft365\ConnectedAccounts\Microsoft365ConnectedAccountProvider;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Microsoft 365 (Exchange Online) email relay provider via Microsoft Graph sendMail.
 * Automatically uses raw RFC 2822 MIME whenever HTML + text multipart or inline cid: images are present.
 */
final class Microsoft365TransportProvider extends AbstractOAuthEmailTransportProvider
{
	public const string KEY = 'microsoft_365';
	public const string PLUGIN_SLUG = 'iikiti-mail-microsoft-365';

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Microsoft 365';
	}

	public function getPluginSlug(): string
	{
		return self::PLUGIN_SLUG;
	}

	public function getConnectedAccountProviderKey(): string
	{
		return Microsoft365ConnectedAccountProvider::KEY;
	}

	public function getDescriptor(): EmailTransportProviderDescriptor
	{
		return new EmailTransportProviderDescriptor(
			key: self::KEY,
			label: $this->getLabel(),
			description: 'Send email through Microsoft 365 / Exchange Online via Graph sendMail using a ConnectedAccount OAuth 2.0 connection.',
			pluginSlug: self::PLUGIN_SLUG,
			authType: 'oauth2',
			connectedAccountProviderKey: Microsoft365ConnectedAccountProvider::KEY,
			supportsWebhooks: false,
			configFields: [
				new EmailTransportFieldDescriptor('connectedAccountId', 'Microsoft 365 Account', 'connected_account', required: true, connectedAccountProvider: Microsoft365ConnectedAccountProvider::KEY),
				new EmailTransportFieldDescriptor('senderMailbox', 'Sender Mailbox (Shared / Send As)', 'email', required: false, help: 'Optional shared mailbox address; defaults to /me.'),
				new EmailTransportFieldDescriptor('saveToSentItems', 'Save to Sent Items (single-body JSON mode)', 'boolean', required: false, default: false, help: 'Graph raw MIME sendMail ignores saveToSentItems and saves by default.'),
			],
		);
	}

	public function validateConfig(array $config): void
	{
		parent::validateConfig($config);
		$senderMailbox = $config['senderMailbox'] ?? null;
		if (is_string($senderMailbox) && '' !== trim($senderMailbox) && false === filter_var(trim($senderMailbox), FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException('Invalid Microsoft 365 senderMailbox email address.');
		}
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		$config = $transport->getConfig();
		$this->validateConfig($config);
		$accessToken = $this->getAccessToken($transport);

		$mailbox = is_string($config['senderMailbox'] ?? null) ? trim($config['senderMailbox']) : '';
		$endpoint = '' !== $mailbox ?
			sprintf('https://graph.microsoft.com/v1.0/users/%s/sendMail', rawurlencode($mailbox)) :
			'https://graph.microsoft.com/v1.0/me/sendMail';

		if (self::hasMultipartOrInline($email)) {
			// Graph JSON sendMail body accepts only a single contentType; use raw RFC 2822 MIME for multipart/inline fidelity.
			// Re-attach Bcc because Message::toString() removes Bcc headers via getPreparedHeaders().
			$mimeString = $email->toString();
			$bccList = $email->getBcc();
			if ([] !== $bccList) {
				$bccHeader = 'Bcc: '.implode(', ', array_map(static fn (Address $a): string => self::formatAddress($a), $bccList))."\r\n";
				$mimeString = $bccHeader.$mimeString;
			}
			$response = $this->sendRawRequest('POST', $endpoint, [
				'headers' => [
					'Authorization' => 'Bearer '.$accessToken,
					'Content-Type' => 'text/plain',
				],
				'body' => base64_encode($mimeString),
			]);
			$this->assertSuccessResponse($response, 'Microsoft 365 Graph API (MIME)');

			return new EmailTransportSendResult(self::getMessageIdHeader($email));
		}

		$htmlBody = $email->getHtmlBody();
		$textBody = $email->getTextBody();
		$hasHtml = is_string($htmlBody) && '' !== $htmlBody;

		$message = [
			'subject' => self::normalizeUtf8($email->getSubject() ?? ''),
			'body' => [
				'contentType' => $hasHtml ? 'HTML' : 'Text',
				'content' => self::normalizeUtf8($hasHtml ? $htmlBody : (is_string($textBody) ? $textBody : '')),
			],
			'toRecipients' => array_map(static fn (Address $a): array => self::formatRecipient($a), $email->getTo()),
		];

		if ([] !== $email->getCc()) {
			$message['ccRecipients'] = array_map(static fn (Address $a): array => self::formatRecipient($a), $email->getCc());
		}
		if ([] !== $email->getBcc()) {
			$message['bccRecipients'] = array_map(static fn (Address $a): array => self::formatRecipient($a), $email->getBcc());
		}
		if ([] !== $email->getReplyTo()) {
			$message['replyTo'] = array_map(static fn (Address $a): array => self::formatRecipient($a), $email->getReplyTo());
		}

		$xHeaders = [];
		foreach (self::extractCustomHeaders($email) as $name => $value) {
			if (str_starts_with(strtolower($name), 'x-')) {
				$xHeaders[] = ['name' => $name, 'value' => $value];
			}
		}
		if ([] !== $xHeaders) {
			$message['internetMessageHeaders'] = $xHeaders;
		}

		$attachments = self::extractAttachments($email);
		if ([] !== $attachments) {
			$message['attachments'] = array_map(static function (array $a): array {
				$item = [
					'@odata.type' => '#microsoft.graph.fileAttachment',
					'name' => $a['filename'],
					'contentType' => $a['contentType'],
					'contentBytes' => $a['bodyBase64'],
					'isInline' => 'inline' === $a['disposition'],
				];
				if (null !== $a['contentId']) {
					$item['contentId'] = $a['contentId'];
				}

				return $item;
			}, $attachments);
		}

		$response = $this->sendJsonRequest('POST', $endpoint, [
			'message' => $message,
			'saveToSentItems' => (bool) ($config['saveToSentItems'] ?? false),
		], [
			'Authorization' => 'Bearer '.$accessToken,
		]);
		$this->assertSuccessResponse($response, 'Microsoft 365 Graph API');

		return new EmailTransportSendResult(self::getMessageIdHeader($email));
	}

	/**
	 * @return array{emailAddress: array{address: string, name?: string}}
	 */
	private static function formatRecipient(Address $address): array
	{
		$ea = ['address' => $address->getAddress()];
		$name = trim(self::normalizeUtf8($address->getName()));
		if ('' !== $name) {
			$ea['name'] = $name;
		}

		return ['emailAddress' => $ea];
	}
}
