<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall\Bot;

use iikiti\CMS\Crypto\ApplicationKeyRotatorInterface;
use iikiti\CMS\Entity\Object\FirewallTrustedAutomation;
use iikiti\CMS\Repository\Object\FirewallTrustedAutomationRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * Re-encrypts legacy and old-key trusted automation HMAC secrets with the active keyring key.
 */
final readonly class FirewallAutomationKeyRotator implements ApplicationKeyRotatorInterface
{
	public function __construct(
		private FirewallTrustedAutomationRepository $automations,
		private FirewallAutomationSecretCipher $cipher,
		private FirewallAutomationKeyring $keyring,
		private ?DatabaseCacheManager $cacheManager = null,
	) {
	}

	public function getLabel(): string
	{
		return 'firewall automation HMAC secrets';
	}

	public function rotate(): int
	{
		if (!$this->keyring->hasActiveKey()) {
			return 0;
		}

		$activeKeyId = $this->keyring->getActiveKeyId();
		$changed = 0;

		/** @var list<FirewallTrustedAutomation> $items */
		$items = $this->automations->findBy([], options: ['cache' => false]);
		foreach ($items as $automation) {
			if ('hmac' !== $automation->getAuthMode()) {
				continue;
			}
			$stored = $automation->getSecretMaterial();
			if (null === $stored || '' === $stored) {
				continue;
			}
			if ($this->cipher->activeKeyId($stored) === $activeKeyId) {
				continue;
			}

			$context = 'site:'.(string) $automation->getSiteId();
			$plain = $this->cipher->decryptHmacSecret($stored, $context);
			if (null === $plain) {
				throw new \UnexpectedValueException(sprintf('Trusted automation "%s" HMAC secret could not be decrypted during key rotation.', $automation->getHandle()));
			}

			$reencrypted = $this->cipher->encryptHmacSecret($plain, $context);
			$verified = $this->cipher->decryptHmacSecret($reencrypted, $context);
			try {
				if (null === $verified || !hash_equals($plain, $verified)) {
					throw new \UnexpectedValueException('Re-encrypted firewall automation HMAC secret failed verification.');
				}
			} finally {
				if (is_string($verified)) {
					sodium_memzero($verified);
				}
				sodium_memzero($plain);
			}

			$automation->setSecretMaterial($reencrypted);
			++$changed;
		}

		if ($changed > 0) {
			$this->cacheManager?->invalidate(FirewallTrustedAutomation::class);
		}

		return $changed;
	}
}
