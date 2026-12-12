<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\SsoOidc\Dto\SsoAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Entity\SsoUserIdentity;
use iikiti\Extension\SsoOidc\Provisioning\SsoProvisioningPolicyInterface;
use iikiti\Extension\SsoOidc\Repository\SsoUserIdentityRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Resolves, auto-links (when enabled), or JIT-provisions a CMS {@see User}
 * for a verified {@see SsoAssertion}.
 */
class SsoUserProvisioner
{
	/**
	 * @param iterable<SsoProvisioningPolicyInterface> $provisioningPolicies
	 */
	public function __construct(
		private readonly SsoUserIdentityRepository $identities,
		private readonly UserRepository $users,
		private readonly EntityManagerInterface $entityManager,
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		#[AutowireIterator('iikiti.sso.provisioning_policy')]
		private readonly iterable $provisioningPolicies = [],
	) {
	}

	/**
	 * @return array{user: User, identity: SsoUserIdentity}
	 */
	public function resolveOrProvision(SsoProvider $provider, SsoAssertion $assertion): array
	{
		$providerId = $provider->getId();
		if (null === $providerId) {
			throw new \LogicException('SsoProvider must be persisted before provisioning users.');
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$existing = $this->identities->findByProviderAndSubject($providerId, $assertion->subject);
		if ($existing instanceof SsoUserIdentity) {
			$user = $this->users->find($existing->getUserId());
			if (!$user instanceof User) {
				throw new \InvalidArgumentException('Linked CMS user account no longer exists.');
			}
			if ($user->isActive()) {
				$existing->setExternalEmail($assertion->email);
				$existing->setLastLoginAt($now);
				$this->entityManager->flush();
			}

			return ['user' => $user, 'identity' => $existing];
		}

		foreach ($this->provisioningPolicies as $policy) {
			$policyUser = $policy->resolveUser($provider, $assertion);
			if ($policyUser instanceof User && null !== $policyUser->getId()) {
				if (!$policyUser->isActive()) {
					throw new \InvalidArgumentException('Account is deactivated.');
				}
				$identity = new SsoUserIdentity($providerId, (int) $policyUser->getId(), $assertion->subject, $assertion->email, $now);
				$identity->setLastLoginAt($now);
				$this->entityManager->persist($identity);
				$this->entityManager->flush();
				$this->auditRecorder?->record(
					'Linked SSO identity via provisioning policy',
					'sso_identity_linked',
					'sso_user_identity',
					$identity->getId(),
					details: [
						'provider_id' => $providerId,
						'user_id' => $policyUser->getId(),
						'method' => 'provisioning_policy',
					],
					siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
				);

				return ['user' => $policyUser, 'identity' => $identity];
			}
		}

		if ($provider->isAllowEmailAutoLink() && null !== $assertion->email && '' !== $assertion->email) {
			if (!$provider->isRequireVerifiedEmail() || $assertion->emailVerified) {
				$matchedUser = $this->findUniqueUserByEmail($assertion->email);
				if ($matchedUser instanceof User && null !== $matchedUser->getId()) {
					if (!$matchedUser->isActive()) {
						throw new \InvalidArgumentException('Account is deactivated.');
					}
					// Never allow a site-scoped provider to auto-link a global admin account (fail closed if policy missing).
					if ($provider->getSiteId() > 0 && (null === $this->siteAccessPolicy || $this->siteAccessPolicy->isGlobalAdmin($matchedUser))) {
						throw new \InvalidArgumentException('Site-scoped SSO providers cannot automatically link global administrator accounts.');
					}

					$identity = new SsoUserIdentity($providerId, (int) $matchedUser->getId(), $assertion->subject, $assertion->email, $now);
					$identity->setLastLoginAt($now);
					$this->entityManager->persist($identity);
					$this->entityManager->flush();
					$this->auditRecorder?->record(
						'Auto-linked SSO identity by verified email',
						'sso_identity_linked',
						'sso_user_identity',
						$identity->getId(),
						details: [
							'provider_id' => $providerId,
							'user_id' => $matchedUser->getId(),
							'method' => 'email_auto_link',
						],
						siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
					);

					return ['user' => $matchedUser, 'identity' => $identity];
				}
			}
		}

		$jitAllowed = $provider->isAllowJitProvisioning();
		if ($jitAllowed) {
			foreach ($this->provisioningPolicies as $policy) {
				if (!$policy->allowJitProvisioning($provider, $assertion)) {
					$jitAllowed = false;
					break;
				}
			}
		}

		if (!$jitAllowed) {
			$this->auditRecorder?->record(
				'SSO login failed: user not provisioned and JIT provisioning is disabled',
				'sso_login_failed',
				'sso_provider',
				$providerId,
				details: [
					'reason' => 'unprovisioned_user',
				],
				siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
			);
			throw new \InvalidArgumentException('No CMS account is linked to this SSO identity and JIT provisioning is disabled.');
		}

		$user = $this->createJitUser($assertion);
		$this->entityManager->persist($user);
		$this->entityManager->flush();

		$userId = $user->getId();
		if (null === $userId) {
			throw new \RuntimeException('Failed to persist JIT-provisioned user.');
		}

		$identity = new SsoUserIdentity($providerId, (int) $userId, $assertion->subject, $assertion->email, $now);
		$identity->setLastLoginAt($now);
		$this->entityManager->persist($identity);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			sprintf('JIT-provisioned SSO user "%s"', (string) $user->getUsername()),
			'sso_user_jit_provisioned',
			'user',
			$userId,
			details: [
				'provider_id' => $providerId,
				'username' => $user->getUsername(),
			],
			siteId: $provider->getSiteId() > 0 ? $provider->getSiteId() : null,
		);

		return ['user' => $user, 'identity' => $identity];
	}

	private function findUniqueUserByEmail(string $email): ?User
	{
		$needle = strtolower(trim($email));
		$conn = $this->entityManager->getConnection();
		$tableName = $conn->quoteSingleIdentifier('object_properties');
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		if (\is_string($schema) && '' !== trim($schema) && 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', trim($schema))) {
			$tableName = $conn->quoteSingleIdentifier(trim($schema)).'.'.$tableName;
		}

		/** @var list<array{object_id: int|string}> $rows */
		$rows = $conn->fetchAllAssociative(
			sprintf(
				"SELECT DISTINCT object_id FROM %s WHERE name = 'emails' AND EXISTS (SELECT 1 FROM jsonb_array_elements_text(CASE WHEN jsonb_typeof(value::jsonb) = 'array' THEN value::jsonb ELSE '[]'::jsonb END) AS elem WHERE lower(trim(elem)) = :email) LIMIT 2",
				$tableName,
			),
			['email' => $needle],
		);

		if (\count($rows) > 1) {
			throw new \InvalidArgumentException('Multiple CMS accounts share this email address; automatic SSO linking refused.');
		}
		if (0 === \count($rows)) {
			return null;
		}

		$user = $this->users->find((int) $rows[0]['object_id']);

		return $user instanceof User ? $user : null;
	}

	private function createJitUser(SsoAssertion $assertion): User
	{
		$baseUsername = $assertion->username ?? $assertion->email ?? ('sso_'.substr(hash('sha256', $assertion->subject), 0, 12));
		$baseUsername = preg_replace('/[^a-zA-Z0-9._@-]/', '_', trim($baseUsername)) ?? 'sso_user';
		$username = $baseUsername;
		$suffix = 1;
		while (null !== $this->users->loadUserByUsername($username)) {
			$username = $baseUsername.'_'.$suffix;
			++$suffix;
		}

		$user = new User();
		$user->setSiteId(0);
		try {
			$user->setCurrentSite(SiteRegistry::getCurrent());
		} catch (\Throwable) {
			// No active site in context.
		}
		$this->setProperty($user, 'username', $username);
		if (null !== $assertion->email && '' !== $assertion->email) {
			$this->setProperty($user, 'emails', [$assertion->email]);
		}
		// Explicitly leave password null so local password login is disabled for SSO-only accounts.
		$this->setProperty($user, 'roles', []);

		return $user;
	}

	private function setProperty(User $user, string $name, mixed $value): void
	{
		$prop = $user->getProperties()->get($name);
		if (!$prop instanceof ObjectProperty) {
			$prop = new ObjectProperty();
			$prop->setName($name);
			$prop->setObject($user);
			$user->getProperties()->set($name, $prop);
		}
		$prop->setValue($value);
	}
}
