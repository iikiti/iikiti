<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;
use iikiti\Extension\EcommerceLicensing\Message\SendLicenseEmailMessage;
use iikiti\Extension\EcommerceLicensing\Service\LicenseKeyService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

#[AsMessageHandler]
final readonly class SendLicenseEmailHandler
{
	public function __construct(
		private EmailSenderInterface $emailSender,
		private EntityManagerInterface $entityManager,
		private LicenseKeyService $keyService,
	) {
	}

	public function __invoke(SendLicenseEmailMessage $message): void
	{
		$license = $this->entityManager->getRepository(License::class)->findOneBy([
			'id' => $message->licenseId,
			'siteId' => $message->siteId,
		]);
		if (!$license instanceof License) {
			return;
		}

		$policy = $this->entityManager->getRepository(LicensePolicy::class)->findOneBy([
			'id' => $license->getPolicyId(),
			'siteId' => $message->siteId,
		]);
		if (!$policy instanceof LicensePolicy) {
			return;
		}

		$context = $message->context;
		unset($context['license_key']);

		if ($message->includeKey) {
			// Do not email a plaintext key if the license was revoked before the worker ran.
			if (License::STATE_REVOKED === $license->getState()) {
				return;
			}
			if ($policy->isIncludeKeyInEmail()) {
				$context['license_key'] = $this->keyService->decryptLicenseKey(
					$message->siteId,
					$license->getPolicyId(),
					$license->getEncryptionKeyId(),
					$license->getKeyCiphertext(),
				);
			}
		}

		$this->emailSender->send(new OutboundEmail(
			senderKey: $message->senderKey,
			siteId: $message->siteId,
			recipients: [new Address($message->recipientEmail)],
			context: $context,
		));
	}
}
