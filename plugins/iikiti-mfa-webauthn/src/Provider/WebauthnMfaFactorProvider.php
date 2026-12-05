<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Provider;

use iikiti\CMS\Authentication\Mfa\MfaFactorContextContributorInterface;
use iikiti\CMS\Authentication\Mfa\MfaFactorProviderInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Workflow\FormStepInterface;
use iikiti\CMS\Workflow\Step\Mfa\MfaFactorStepAdapter;
use iikiti\Extension\MfaWebauthn\MfaWebauthnBundle;
use iikiti\Extension\MfaWebauthn\Repository\WebauthnCredentialRepository;
use iikiti\Extension\MfaWebauthn\Service\WebauthnService;
use iikiti\Extension\MfaWebauthn\Step\WebauthnVerificationStep;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;

final class WebauthnMfaFactorProvider implements MfaFactorProviderInterface, MfaFactorContextContributorInterface
{
	public function __construct(
		private readonly WebauthnService $webauthn,
		private readonly WebauthnCredentialRepository $credentials,
		private readonly UserRepository $users,
		private readonly RequestStack $requestStack,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function getKey(): string
	{
		return 'webauthn';
	}

	public function getProofKey(): string
	{
		return 'webauthn_verified';
	}

	public function getVersion(): string
	{
		return 'webauthn-1';
	}

	public function isAvailableFor(User $user): bool
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(MfaWebauthnBundle::PLUGIN_SLUG)) {
			return false;
		}
		$userId = $user->getId();
		if (null === $userId) {
			return false;
		}

		return $this->credentials->countActiveByUserId((int) $userId) > 0;
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function createStep(string $placeId, array $context): ?FormStepInterface
	{
		$userId = $context['user_id'] ?? null;
		if (!\is_int($userId)) {
			return null;
		}
		$user = $this->users->find($userId);
		if (!$user instanceof User) {
			return null;
		}

		return new MfaFactorStepAdapter(
			$placeId,
			new WebauthnVerificationStep($this->webauthn, $this->requestStack, $user),
		);
	}

	public function contributePolicyMaterial(User $user): array
	{
		$userId = $user->getId();
		if (null === $userId) {
			return ['credentialHashes' => []];
		}

		$hashes = array_map(
			static fn ($credential): string => $credential->getCredentialIdHash(),
			$this->credentials->findActiveByUserId((int) $userId),
		);
		sort($hashes);

		return ['credentialHashes' => $hashes];
	}

	public function contributeSessionContext(User $user): array
	{
		return [];
	}

	public function getAuthenticationMethods(array $context): array
	{
		$methods = [AuthenticationMethod::HARDWARE_KEY];
		if (true === ($context['webauthn_uv'] ?? false)) {
			$methods[] = AuthenticationMethod::USER_PRESENCE;
		}

		return $methods;
	}
}
