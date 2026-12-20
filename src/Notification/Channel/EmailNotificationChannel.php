<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Channel;

use iikiti\CMS\Entity\Notification\Notification;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Notification\NotificationChannelInterface;
use iikiti\CMS\Notification\NotificationDeliveryResult;
use iikiti\CMS\Notification\NotificationEmailSenderProvider;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\Mime\Address;

final readonly class EmailNotificationChannel implements NotificationChannelInterface
{
	public function __construct(
		private EmailSenderInterface $emailSender,
		private ?SiteRepository $sites = null,
	) {
	}

	public function getKey(): string
	{
		return 'email';
	}

	public function getLabel(): string
	{
		return 'Email';
	}

	public function supportsDigest(): bool
	{
		return true;
	}

	public function isAvailableForSite(?Site $site): bool
	{
		return true;
	}

	public function deliver(NotificationMessage $message, User $recipient, ?Notification $storedNotification = null): NotificationDeliveryResult
	{
		$emailAddress = $this->resolvePrimaryEmail($recipient);
		if (null === $emailAddress) {
			return new NotificationDeliveryResult(false, $this->getKey(), 'no_recipient_email');
		}

		$absoluteUrl = $this->resolveSafeEmailUrl($message->actionUrl, $message->siteId);
		$escapedTitle = htmlspecialchars($message->title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$escapedBody = nl2br(htmlspecialchars($message->body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
		$html = '<h2>'.$escapedTitle.'</h2><p>'.$escapedBody.'</p>';
		if (null !== $absoluteUrl) {
			$escapedUrl = htmlspecialchars($absoluteUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$html .= '<p><a href="'.$escapedUrl.'">Open in iikiti</a></p>';
		}

		$text = $message->title."\n\n".$message->body;
		if (null !== $absoluteUrl) {
			$text .= "\n\n".$absoluteUrl;
		}

		$idempotencyKey = null !== $storedNotification && null !== $storedNotification->getId() ?
			'notif_email_'.$storedNotification->getId() :
			null;

		$result = $this->emailSender->send(new OutboundEmail(
			senderKey: NotificationEmailSenderProvider::INSTANT,
			siteId: $message->siteId,
			recipients: [new Address($emailAddress)],
			context: [
				'category' => $message->category,
				'title' => $message->title,
				'body' => $message->body,
				'actionUrl' => $absoluteUrl,
				'severity' => $message->severity->value,
			],
			locale: $recipient->getPreferredLocale()?->getTag(),
			idempotencyKey: $idempotencyKey,
			subjectOverride: $message->title,
			htmlOverride: $html,
			textOverride: $text,
		));

		return new NotificationDeliveryResult(
			sent: $result->isOk(),
			channel: $this->getKey(),
			reason: $result->isOk() ? null : ($result->error ?? 'send_failed'),
			notificationId: $storedNotification?->getId(),
		);
	}

	private function resolveSafeEmailUrl(?string $raw, int $siteId): ?string
	{
		if (null === $raw || '' === trim($raw)) {
			return null;
		}
		$trimmed = trim($raw);
		if (UriHelper::isSafeInternalPath($trimmed) && $siteId > 0 && null !== $this->sites) {
			$site = $this->sites->find($siteId);
			if ($site instanceof Site) {
				foreach ($site->getProperties() as $prop) {
					if (Site::DOMAIN_PROPERTY_KEY === $prop->getName() && !$prop->isSecret() && is_scalar($prop->getValue())) {
						$domain = trim((string) $prop->getValue());
						if ('' !== $domain) {
							$trimmed = (str_starts_with($domain, 'http://') || str_starts_with($domain, 'https://') ? rtrim($domain, '/') : 'https://'.rtrim($domain, '/')).$trimmed;
						}
						break;
					}
				}
			}
		}

		return UriHelper::sanitizeWebUrl($trimmed, ['http', 'https'], allowRootRelative: false);
	}

	private function resolvePrimaryEmail(User $recipient): ?string
	{
		$emails = $recipient->getEmails();
		if (!is_array($emails)) {
			return null;
		}
		foreach ($emails as $email) {
			$trimmed = trim($email);
			if ('' !== $trimmed && false !== filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
				return $trimmed;
			}
		}

		return null;
	}
}
