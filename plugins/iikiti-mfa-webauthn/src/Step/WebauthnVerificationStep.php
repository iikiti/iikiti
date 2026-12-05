<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Step;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Workflow\Step\Mfa\AbstractMfaStep;
use iikiti\Extension\MfaWebauthn\Form\WebauthnVerificationFormType;
use iikiti\Extension\MfaWebauthn\Service\WebauthnService;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Verifies a WebAuthn / Passkey assertion during the MFA challenge workflow.
 */
final class WebauthnVerificationStep extends AbstractMfaStep
{
	private bool $lastUserVerified = false;

	public function __construct(
		private readonly WebauthnService $webauthn,
		private readonly RequestStack $requestStack,
		private readonly User $user,
	) {
		parent::__construct('mfa_webauthn', 'Passkey / Security Key verification', WebauthnVerificationFormType::class, true, false);
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function validate(array $context): bool
	{
		$assertion = $context['assertion'] ?? null;
		if (!\is_string($assertion) || '' === trim($assertion)) {
			return false;
		}
		$request = $this->requestStack->getCurrentRequest();
		if (null === $request) {
			return false;
		}

		try {
			$result = $this->webauthn->verifyAssertion($assertion, $this->user, $request, false);
			$this->lastUserVerified = $result->userVerified;

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $context
	 *
	 * @return array<string, mixed>
	 */
	public function process(array $data, array $context): array
	{
		return [
			'webauthn_verified' => true,
			'webauthn_uv' => $this->lastUserVerified,
		];
	}
}
