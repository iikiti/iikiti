<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Dto;

use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\MfaWebauthn\Entity\WebauthnCredential;

final readonly class WebauthnAssertionResult
{
	public function __construct(
		public User $user,
		public WebauthnCredential $credential,
		public bool $userVerified,
	) {
	}
}
