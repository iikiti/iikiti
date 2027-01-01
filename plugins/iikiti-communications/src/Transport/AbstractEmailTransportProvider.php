<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Shared base class for all email relay providers.
 * Centralizes UTF-8 normalization, attachment extraction (regular + inline cid:),
 * header helpers, and sanitized error handling.
 */
abstract class AbstractEmailTransportProvider implements EmailTransportProviderInterface
{
	public function getSecretKeys(): array
	{
		return [];
	}

	public function hasRequiredCredentials(EmailTransport $transport, CommunicationsSecretStore $secretStore): bool
	{
		return true;
	}

	public function prepareMessage(Email $email, EmailTransport $transport): void
	{
		// Optional override for provider-specific outbound headers.
	}

	/**
	 * Extracts regular and inline (cid:) attachments from a Mime Email.
	 *
	 * @return list<array{filename: string, contentType: string, bodyBase64: string, disposition: string, contentId: ?string}>
	 */
	public static function extractAttachments(Email $email): array
	{
		$items = [];
		foreach ($email->getAttachments() as $part) {
			if (!$part instanceof DataPart) {
				continue;
			}
			$disposition = strtolower($part->getDisposition() ?? 'attachment');
			$contentId = $part->hasContentId() ?
				trim($part->getContentId(), '<>') :
				('inline' === $disposition ? trim($part->getName() ?? $part->getFilename() ?? '', '<>') : null);
			$filename = $part->getFilename() ?? 'attachment';
			$items[] = [
				'filename' => self::normalizeUtf8($filename),
				'contentType' => $part->getMediaType().'/'.$part->getMediaSubtype(),
				'bodyBase64' => base64_encode($part->getBody()),
				'disposition' => 'inline' === $disposition ? 'inline' : 'attachment',
				'contentId' => '' !== ($contentId ?? '') ? $contentId : null,
			];
		}

		return $items;
	}

	/**
	 * Extracts custom X-* / non-structural headers from a Mime Email.
	 *
	 * @return array<string, string>
	 */
	public static function extractCustomHeaders(Email $email): array
	{
		$skip = ['from', 'to', 'cc', 'bcc', 'reply-to', 'subject', 'date', 'message-id', 'mime-version', 'content-type', 'content-transfer-encoding', 'return-path'];
		$headers = [];
		foreach ($email->getHeaders()->all() as $header) {
			$name = $header->getName();
			if (in_array(strtolower($name), $skip, true)) {
				continue;
			}
			$headers[$name] = self::normalizeUtf8($header->getBodyAsString());
		}

		return $headers;
	}

	public static function hasMultipartOrInline(Email $email): bool
	{
		$hasText = null !== $email->getTextBody() && '' !== $email->getTextBody();
		$hasHtml = null !== $email->getHtmlBody() && '' !== $email->getHtmlBody();
		if ($hasText && $hasHtml) {
			return true;
		}
		foreach ($email->getAttachments() as $part) {
			if ($part instanceof DataPart && 'inline' === strtolower($part->getDisposition() ?? '')) {
				return true;
			}
		}

		return false;
	}

	public static function getMessageIdHeader(Email $email): ?string
	{
		$header = $email->getHeaders()->get('Message-ID');
		if (null === $header) {
			return null;
		}
		$value = trim($header->getBodyAsString(), " \t\n\r<>");

		return '' !== $value ? $value : null;
	}

	public static function normalizeUtf8(string $value): string
	{
		if (mb_check_encoding($value, 'UTF-8')) {
			return $value;
		}

		return mb_convert_encoding($value, 'UTF-8', 'UTF-8');
	}

	/**
	 * Formats an Address as `Name <email>` or plain `email` with normalized UTF-8 display name.
	 */
	public static function formatAddress(Address $address): string
	{
		$name = trim(self::normalizeUtf8($address->getName()));
		if ('' === $name) {
			return $address->getAddress();
		}

		return sprintf('"%s" <%s>', str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $name), $address->getAddress());
	}

	public static function sanitizeProviderError(string $message, string $fallback = 'Email provider delivery failed.'): string
	{
		return ConnectorErrorSanitizer::sanitize($message, $fallback);
	}
}
