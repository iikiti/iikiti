<?php

declare(strict_types=1);

namespace iikiti\Extension\MailGoogleWorkspace\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Transport\AbstractOAuthEmailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailTransportFieldDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use iikiti\Extension\MailGoogleWorkspace\ConnectedAccounts\GoogleWorkspaceConnectedAccountProvider;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Google Workspace (Gmail API) email relay provider using ConnectedAccount OAuth 2.0 + raw RFC 2822 MIME.
 */
final class GoogleWorkspaceTransportProvider extends AbstractOAuthEmailTransportProvider
{
	public const string KEY = 'google_workspace';
	public const string PLUGIN_SLUG = 'iikiti-mail-google-workspace';

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Google Workspace';
	}

	public function getPluginSlug(): string
	{
		return self::PLUGIN_SLUG;
	}

	public function getConnectedAccountProviderKey(): string
	{
		return GoogleWorkspaceConnectedAccountProvider::KEY;
	}

	public function getDescriptor(): EmailTransportProviderDescriptor
	{
		return new EmailTransportProviderDescriptor(
			key: self::KEY,
			label: $this->getLabel(),
			description: 'Send email through Google Workspace via Gmail API using a ConnectedAccount OAuth 2.0 connection.',
			pluginSlug: self::PLUGIN_SLUG,
			authType: 'oauth2',
			connectedAccountProviderKey: GoogleWorkspaceConnectedAccountProvider::KEY,
			supportsWebhooks: false,
			configFields: [
				new EmailTransportFieldDescriptor('connectedAccountId', 'Google Workspace Account', 'connected_account', required: true, connectedAccountProvider: GoogleWorkspaceConnectedAccountProvider::KEY),
				new EmailTransportFieldDescriptor('delegatedFrom', 'Send-As Alias Email', 'email', required: false, help: 'Optional verified Send-As alias in Gmail.'),
			],
		);
	}

	public function validateConfig(array $config): void
	{
		parent::validateConfig($config);
		$delegatedFrom = $config['delegatedFrom'] ?? null;
		if (is_string($delegatedFrom) && '' !== trim($delegatedFrom) && false === filter_var(trim($delegatedFrom), FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException('Invalid delegatedFrom email address.');
		}
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		$this->validateConfig($transport->getConfig());
		$accessToken = $this->getAccessToken($transport);

		$outbound = clone $email;
		$delegatedFrom = $transport->getConfig()['delegatedFrom'] ?? null;
		if (is_string($delegatedFrom) && '' !== trim($delegatedFrom)) {
			$fromList = $outbound->getFrom();
			$fromName = [] !== $fromList ? $fromList[0]->getName() : '';
			$outbound->from('' !== $fromName ? new Address(trim($delegatedFrom), $fromName) : new Address(trim($delegatedFrom)));
		}

		// Message::toString() strips Bcc headers via getPreparedHeaders(); re-attach Bcc so Gmail delivers to them.
		$mimeString = $outbound->toString();
		$bccList = $outbound->getBcc();
		if ([] !== $bccList) {
			$bccHeader = 'Bcc: '.implode(', ', array_map(static fn (Address $a): string => self::formatAddress($a), $bccList))."\r\n";
			$mimeString = $bccHeader.$mimeString;
		}

		// Gmail API expects base64url-encoded RFC 2822 MIME message (preserves full UTF-8, multipart, and inline cid: attachments).
		$raw = rtrim(strtr(base64_encode($mimeString), '+/', '-_'), '=');

		$response = $this->sendJsonRequest(
			'POST',
			'https://gmail.googleapis.com/gmail/v1/users/me/messages/send',
			['raw' => $raw],
			['Authorization' => 'Bearer '.$accessToken],
		);
		$this->assertSuccessResponse($response, 'Google Workspace Gmail API');

		$data = json_decode($response->getContent(false), true);
		$messageId = is_array($data) && is_string($data['id'] ?? null) ? $data['id'] : self::getMessageIdHeader($outbound);

		return new EmailTransportSendResult($messageId);
	}
}
