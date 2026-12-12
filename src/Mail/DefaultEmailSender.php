<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Twig\Environment;

#[Autoconfigure(lazy: true)]
class DefaultEmailSender implements EmailSenderInterface
{
	private const int MAX_SUBJECT_LENGTH = 255;

	public function __construct(
		private readonly MailerInterface $mailer,
		private readonly Environment $twig,
		private readonly EmailSenderRegistry $registry,
		#[Autowire('%mailer_from_email%')]
		private readonly string $defaultFromEmail,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	public function send(OutboundEmail $email): EmailSendResult
	{
		$descriptor = $this->registry->get($email->senderKey);

		$rawSubject = null !== $email->subjectOverride ?
			$email->subjectOverride :
			self::interpolateSubject($descriptor->defaultSubject, $email->context);
		$subject = self::sanitizeSubject($rawSubject);

		$textBody = null !== $email->textOverride ?
			$email->textOverride :
			$this->twig->render($descriptor->defaultTextTemplate, $email->context);

		$htmlBody = null !== $email->htmlOverride ?
			$email->htmlOverride :
			(null !== $descriptor->defaultHtmlTemplate ?
				$this->twig->render($descriptor->defaultHtmlTemplate, $email->context) :
				null);

		$message = new Email()->
			from($email->fromOverride ?? new Address($this->defaultFromEmail))->
			to(...$email->recipients)->
			subject($subject)->
			text($textBody);

		if (null !== $htmlBody && '' !== trim($htmlBody)) {
			$message->html($htmlBody);
		}
		if (null !== $email->replyTo) {
			$message->replyTo($email->replyTo);
		}
		foreach ($email->attachments as $attachment) {
			$message->attach($attachment->body, $attachment->filename, $attachment->contentType);
		}

		$this->mailer->send($message);
		$this->logger?->debug('Sent email via DefaultEmailSender.', [
			'senderKey' => $email->senderKey,
			'siteId' => $email->siteId,
			'recipientCount' => count($email->recipients),
		]);

		return EmailSendResult::sent();
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public static function interpolateSubject(string $template, array $context): string
	{
		return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/', static function (array $matches) use ($context): string {
			$value = self::resolvePath($context, $matches[1]);

			return is_scalar($value) ? (string) $value : '';
		}, $template);
	}

	public static function sanitizeSubject(string $subject): string
	{
		$cleaned = str_replace(["\r", "\n", "\0"], ' ', $subject);
		$cleaned = trim((string) preg_replace('/\s+/', ' ', $cleaned));

		if (mb_strlen($cleaned) > self::MAX_SUBJECT_LENGTH) {
			$cleaned = mb_substr($cleaned, 0, self::MAX_SUBJECT_LENGTH);
		}

		return $cleaned;
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private static function resolvePath(array $context, string $path): mixed
	{
		$current = $context;
		foreach (explode('.', $path) as $segment) {
			if (!is_array($current) || !array_key_exists($segment, $current)) {
				return null;
			}
			$current = $current[$segment];
		}

		return $current;
	}
}
