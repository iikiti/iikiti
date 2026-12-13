<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Service;

use Cose\Algorithms;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\Extension\MfaWebauthn\Dto\WebauthnAssertionResult;
use iikiti\Extension\MfaWebauthn\Entity\WebauthnCredential;
use iikiti\Extension\MfaWebauthn\Repository\WebauthnCredentialRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Core WebAuthn / FIDO2 registration and assertion service backed by `web-auth/webauthn-lib`.
 */
class WebauthnService
{
	private ?SerializerInterface $serializer = null;

	public function __construct(
		private readonly WebauthnCredentialRepository $credentials,
		private readonly UserRepository $users,
		private readonly EntityManagerInterface $entityManager,
		private readonly WebauthnRelyingPartyResolver $rpResolver,
		private readonly WebauthnChallengeStore $challengeStore,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	private function getSerializer(): SerializerInterface
	{
		if (null !== $this->serializer) {
			return $this->serializer;
		}
		if (!class_exists(AttestationStatementSupportManager::class)) {
			throw new \RuntimeException('Required package web-auth/webauthn-lib is not installed. Run "php bin/console iikiti:plugin:sync-packages".');
		}
		$attestationManager = AttestationStatementSupportManager::create();
		$attestationManager->add(NoneAttestationStatementSupport::create());

		return $this->serializer = new WebauthnSerializerFactory($attestationManager)->create();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function createRegistrationOptions(User $user, Request $request): array
	{
		$rawUserId = $user->getId();
		if (null === $rawUserId) {
			throw new \LogicException('Cannot register a passkey for an unpersisted user.');
		}
		$userId = (int) $rawUserId;

		$rpId = $this->rpResolver->resolveRpId($request);
		$rpName = $this->rpResolver->resolveRpName($request);
		$userHandle = $this->credentials->findUserHandleForUser($userId) ??
			bin2hex(random_bytes(32));
		$challenge = $this->challengeStore->issue(WebauthnChallengeStore::PURPOSE_REGISTER, $rpId, $userId, $userHandle);

		$exclude = [];
		foreach ($this->credentials->findActiveByUserId($userId) as $existing) {
			$rawId = $this->base64UrlDecode($existing->getCredentialId());
			if (null !== $rawId) {
				$exclude[] = PublicKeyCredentialDescriptor::create(
					PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
					$rawId,
					$existing->getTransports(),
				);
			}
		}

		$options = PublicKeyCredentialCreationOptions::create(
			rp: PublicKeyCredentialRpEntity::create($rpName, $rpId),
			user: PublicKeyCredentialUserEntity::create(
				name: $user->getUserIdentifier(),
				id: $userHandle,
				displayName: $user->getUserIdentifier(),
			),
			challenge: $challenge,
			pubKeyCredParams: [
				PublicKeyCredentialParameters::create('public-key', Algorithms::COSE_ALGORITHM_ES256),
				PublicKeyCredentialParameters::create('public-key', Algorithms::COSE_ALGORITHM_RS256),
				PublicKeyCredentialParameters::create('public-key', Algorithms::COSE_ALGORITHM_EDDSA),
			],
			authenticatorSelection: AuthenticatorSelectionCriteria::create(
				userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
				residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
			),
			attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
			excludeCredentials: $exclude,
			timeout: 60000,
		);

		$json = $this->getSerializer()->serialize($options, 'json');
		/** @var array<string, mixed> $decoded */
		$decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

		return $decoded;
	}

	public function verifyRegistration(User $user, string $attestationJson, string $label, Request $request): WebauthnCredential
	{
		$rawUserId = $user->getId();
		if (null === $rawUserId) {
			throw new \LogicException('Cannot register a passkey for an unpersisted user.');
		}
		$userId = (int) $rawUserId;

		$rpId = $this->rpResolver->resolveRpId($request);
		$rpName = $this->rpResolver->resolveRpName($request);
		$consumed = $this->challengeStore->consume(WebauthnChallengeStore::PURPOSE_REGISTER, $rpId, $userId);
		if (null === $consumed) {
			throw new \InvalidArgumentException('WebAuthn registration challenge is missing or expired.');
		}

		$userHandle = $consumed['userHandle'] ?? $this->credentials->findUserHandleForUser($userId);
		if (null === $userHandle || '' === $userHandle) {
			throw new \InvalidArgumentException('WebAuthn registration userHandle is missing from challenge session.');
		}

		$creationOptions = PublicKeyCredentialCreationOptions::create(
			rp: PublicKeyCredentialRpEntity::create($rpName, $rpId),
			user: PublicKeyCredentialUserEntity::create($user->getUserIdentifier(), $userHandle, $user->getUserIdentifier()),
			challenge: $consumed['challenge'],
			pubKeyCredParams: [
				PublicKeyCredentialParameters::create('public-key', Algorithms::COSE_ALGORITHM_ES256),
				PublicKeyCredentialParameters::create('public-key', Algorithms::COSE_ALGORITHM_RS256),
				PublicKeyCredentialParameters::create('public-key', Algorithms::COSE_ALGORITHM_EDDSA),
			],
			authenticatorSelection: AuthenticatorSelectionCriteria::create(
				userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
				residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
			),
			attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
		);

		$credential = $this->getSerializer()->deserialize($attestationJson, PublicKeyCredential::class, 'json');
		if (!$credential->response instanceof AuthenticatorAttestationResponse) {
			throw new \InvalidArgumentException('Invalid WebAuthn attestation payload.');
		}

		$csmFactory = new CeremonyStepManagerFactory();
		$csmFactory->setAllowedOrigins($this->rpResolver->resolveAllowedOrigins($request), true);
		$validator = AuthenticatorAttestationResponseValidator::create($csmFactory->creationCeremony());
		$record = $validator->check($credential->response, $creationOptions, $request->getHost());

		$encodedId = $this->base64UrlEncode($record->publicKeyCredentialId);
		if (null !== $this->credentials->findAnyByCredentialId($encodedId)) {
			throw new \InvalidArgumentException('This passkey is already registered.');
		}

		$entity = new WebauthnCredential(
			userId: $userId,
			credentialId: $encodedId,
			publicKeyCose: $this->base64UrlEncode($record->credentialPublicKey),
			userHandle: $userHandle,
			label: $label,
			signCount: $record->counter,
			aaguid: $record->aaguid->toRfc4122(),
			transports: array_values($record->transports),
			backupEligible: $record->backupEligible ?? false,
			backupState: $record->backupStatus ?? false,
		);

		$this->entityManager->persist($entity);
		$this->entityManager->flush();

		$this->audit('webauthn_credential_registered', 'Registered WebAuthn passkey', [
			'user_id' => $userId,
			'credential_id' => $entity->getId(),
			'label' => $entity->getLabel(),
		]);

		return $entity;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function createAssertionOptions(?User $user, Request $request, bool $passwordless): array
	{
		$rpId = $this->rpResolver->resolveRpId($request);
		$purpose = $passwordless ? WebauthnChallengeStore::PURPOSE_LOGIN : WebauthnChallengeStore::PURPOSE_MFA;
		$userId = $passwordless ? null : (null !== $user?->getId() ? (int) $user->getId() : null);
		$challenge = $this->challengeStore->issue($purpose, $rpId, $userId);

		$allowCredentials = [];
		if (!$passwordless && null !== $userId) {
			foreach ($this->credentials->findActiveByUserId($userId) as $cred) {
				$rawId = $this->base64UrlDecode($cred->getCredentialId());
				if (null !== $rawId) {
					$allowCredentials[] = PublicKeyCredentialDescriptor::create(
						PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
						$rawId,
						$cred->getTransports(),
					);
				}
			}
		}

		$options = PublicKeyCredentialRequestOptions::create(
			challenge: $challenge,
			rpId: $rpId,
			allowCredentials: $allowCredentials,
			userVerification: $passwordless ?
				PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED :
				PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED,
			timeout: 60000,
		);

		$json = $this->getSerializer()->serialize($options, 'json');
		/** @var array<string, mixed> $decoded */
		$decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

		return $decoded;
	}

	public function verifyAssertion(
		string $assertionJson,
		?User $expectedUser,
		Request $request,
		bool $requireUserVerification,
	): WebauthnAssertionResult {
		$rpId = $this->rpResolver->resolveRpId($request);
		$purpose = null === $expectedUser ? WebauthnChallengeStore::PURPOSE_LOGIN : WebauthnChallengeStore::PURPOSE_MFA;
		$expectedUserId = null !== $expectedUser?->getId() ? (int) $expectedUser->getId() : null;

		$consumed = $this->challengeStore->consume($purpose, $rpId, $expectedUserId);
		if (null === $consumed) {
			$this->audit('webauthn_auth_failed', 'WebAuthn authentication failed: challenge missing or expired', ['reason' => 'challenge_missing_or_expired']);
			throw new \InvalidArgumentException('WebAuthn challenge is missing or expired.');
		}

		$publicKeyCredential = $this->getSerializer()->deserialize($assertionJson, PublicKeyCredential::class, 'json');
		if (!$publicKeyCredential->response instanceof AuthenticatorAssertionResponse) {
			$this->audit('webauthn_auth_failed', 'WebAuthn authentication failed: invalid assertion payload', ['reason' => 'invalid_payload']);
			throw new \InvalidArgumentException('Invalid WebAuthn assertion payload.');
		}

		$encodedId = $this->base64UrlEncode($publicKeyCredential->rawId);
		$stored = $this->credentials->findActiveByCredentialId($encodedId);
		if (null === $stored) {
			$this->audit('webauthn_auth_failed', 'WebAuthn authentication failed: unknown or revoked credential', ['reason' => 'unknown_credential']);
			throw new \InvalidArgumentException('Unknown or revoked WebAuthn credential.');
		}

		if (null !== $expectedUserId && $stored->getUserId() !== $expectedUserId) {
			$this->audit('webauthn_auth_failed', 'WebAuthn authentication failed: credential user mismatch', ['reason' => 'user_mismatch', 'expected_user_id' => $expectedUserId]);
			throw new \InvalidArgumentException('Credential does not belong to the authenticated user.');
		}

		$user = $expectedUser ?? $this->users->find($stored->getUserId());
		if (!$user instanceof User) {
			throw new \InvalidArgumentException('Credential owner account no longer exists.');
		}

		$rawPublicKey = $this->base64UrlDecode($stored->getPublicKeyCose());
		if (null === $rawPublicKey) {
			throw new \LogicException('Stored WebAuthn public key is corrupted.');
		}

		$record = new CredentialRecord(
			publicKeyCredentialId: $publicKeyCredential->rawId,
			type: PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
			transports: $stored->getTransports(),
			attestationType: 'none',
			trustPath: EmptyTrustPath::create(),
			aaguid: null !== $stored->getAaguid() ? Uuid::fromString($stored->getAaguid()) : Uuid::fromString('00000000-0000-0000-0000-000000000000'),
			credentialPublicKey: $rawPublicKey,
			userHandle: $stored->getUserHandle(),
			counter: $stored->getSignCount(),
			backupEligible: $stored->isBackupEligible(),
			backupStatus: $stored->isBackupState(),
		);

		$requestOptions = PublicKeyCredentialRequestOptions::create(
			challenge: $consumed['challenge'],
			rpId: $rpId,
			userVerification: $requireUserVerification ?
				PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED :
				PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED,
		);

		$csmFactory = new CeremonyStepManagerFactory();
		$csmFactory->setAllowedOrigins($this->rpResolver->resolveAllowedOrigins($request), true);
		$validator = AuthenticatorAssertionResponseValidator::create($csmFactory->requestCeremony());

		$previousCount = $stored->getSignCount();
		try {
			// Pass null as userHandle in passwordless mode so webauthn-lib enforces
			// that the authenticator returned a non-empty discoverable userHandle.
			$updatedRecord = $validator->check(
				$record,
				$publicKeyCredential->response,
				$requestOptions,
				$request->getHost(),
				null === $expectedUser ? null : $stored->getUserHandle(),
			);
		} catch (\Throwable $exception) {
			$reportedCount = $publicKeyCredential->response->authenticatorData->signCount;
			if (($previousCount > 0 || $reportedCount > 0) && $reportedCount <= $previousCount) {
				$this->audit('webauthn_clone_detected', 'Potential cloned WebAuthn authenticator detected', [
					'user_id' => $stored->getUserId(),
					'credential_id' => $stored->getId(),
					'previous_sign_count' => $previousCount,
					'reported_sign_count' => $reportedCount,
				]);
			} else {
				$this->audit('webauthn_auth_failed', 'WebAuthn authentication failed: assertion verification failed', [
					'user_id' => $stored->getUserId(),
					'reason' => 'verification_failed',
				]);
			}
			throw new \InvalidArgumentException($exception->getMessage(), 0, $exception);
		}

		$newCount = $updatedRecord->counter;
		if (($previousCount > 0 || $newCount > 0) && $newCount <= $previousCount) {
			$this->audit('webauthn_clone_detected', 'Potential cloned WebAuthn authenticator detected (signCount regression)', [
				'user_id' => $stored->getUserId(),
				'credential_id' => $stored->getId(),
				'previous_sign_count' => $previousCount,
				'reported_sign_count' => $newCount,
			]);
			throw new \InvalidArgumentException('Potential cloned authenticator detected (signCount regression).');
		}

		$userVerified = $publicKeyCredential->response->authenticatorData->isUserVerified();
		if ($requireUserVerification && !$userVerified) {
			$this->audit('webauthn_auth_failed', 'WebAuthn authentication failed: user verification required', ['user_id' => $stored->getUserId(), 'reason' => 'uv_required']);
			throw new \InvalidArgumentException('User verification is required for passwordless sign-in.');
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if ($previousCount > 0 || $newCount > 0) {
			$updatedRows = $this->entityManager->createQueryBuilder()->
				update(WebauthnCredential::class, 'c')->
				set('c.signCount', ':newCount')->
				set('c.backupState', ':backupState')->
				set('c.lastUsedAt', ':lastUsedAt')->
				where('c.id = :id')->
				andWhere('c.signCount = :prevCount')->
				andWhere('c.revokedAt IS NULL')->
				setParameter('newCount', $newCount)->
				setParameter('backupState', $updatedRecord->backupStatus ?? $stored->isBackupState())->
				setParameter('lastUsedAt', $now)->
				setParameter('id', $stored->getId())->
				setParameter('prevCount', $previousCount)->
				getQuery()->
				execute();

			if (1 !== $updatedRows) {
				$this->audit('webauthn_clone_detected', 'Potential cloned WebAuthn authenticator detected (concurrent signCount conflict)', [
					'user_id' => $stored->getUserId(),
					'credential_id' => $stored->getId(),
					'previous_sign_count' => $previousCount,
					'reported_sign_count' => $newCount,
					'reason' => 'concurrent_sign_count_conflict',
				]);
				throw new \InvalidArgumentException('Concurrent authenticator counter conflict detected.');
			}
			$stored->setSignCount($newCount);
			$stored->setBackupState($updatedRecord->backupStatus ?? $stored->isBackupState());
			$stored->setLastUsedAt($now);
		} else {
			$stored->setBackupState($updatedRecord->backupStatus ?? $stored->isBackupState());
			$stored->setLastUsedAt($now);
			$this->entityManager->flush();
		}

		$this->audit('webauthn_auth_succeeded', 'WebAuthn authentication succeeded', [
			'user_id' => $stored->getUserId(),
			'credential_id' => $stored->getId(),
			'user_verified' => $userVerified,
			'mode' => null === $expectedUser ? 'passwordless' : 'mfa',
		]);

		return new WebauthnAssertionResult($user, $stored, $userVerified);
	}

	private function base64UrlEncode(string $binary): string
	{
		return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
	}

	private function base64UrlDecode(string $encoded): ?string
	{
		$padded = strtr($encoded, '-_', '+/');
		$remainder = strlen($padded) % 4;
		if (0 !== $remainder) {
			$padded .= str_repeat('=', 4 - $remainder);
		}
		$decoded = base64_decode($padded, true);

		return false === $decoded ? null : $decoded;
	}

	/**
	 * @param array<string, mixed> $details
	 */
	private function audit(string $action, string $summary, array $details): void
	{
		$objectId = $details['credential_id'] ?? $details['user_id'] ?? null;
		$this->auditRecorder?->record(
			$summary,
			$action,
			'webauthn_credential',
			\is_int($objectId) || \is_string($objectId) ? $objectId : null,
			details: $details,
		);
	}
}
