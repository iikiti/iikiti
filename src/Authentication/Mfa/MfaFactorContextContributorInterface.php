<?php

declare(strict_types=1);

namespace iikiti\CMS\Authentication\Mfa;

use iikiti\CMS\Entity\Object\User;

/**
 * Optional companion interface for {@see MfaFactorProviderInterface} services
 * that need to contribute policy fingerprint material, session context, or
 * RFC 8176 authentication methods without hardcoding factor keys in core.
 */
interface MfaFactorContextContributorInterface
{
	/**
	 * Returns deterministic, JSON-serializable material mixed into the MFA
	 * policy fingerprint so credential changes invalidate in-flight challenges.
	 *
	 * @return array<string, mixed>
	 */
	public function contributePolicyMaterial(User $user): array;

	/**
	 * Returns additional context keys seeded into the MFA workflow session.
	 *
	 * @return array<string, mixed>
	 */
	public function contributeSessionContext(User $user): array;

	/**
	 * Returns Symfony Security RFC 8176 {@see \Symfony\Component\Security\Core\Authentication\AuthenticationMethod}
	 * identifiers satisfied by this factor given the completed workflow context.
	 *
	 * @param array<string, mixed> $context
	 *
	 * @return list<string>
	 */
	public function getAuthenticationMethods(array $context): array;
}
