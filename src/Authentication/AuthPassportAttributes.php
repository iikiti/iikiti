<?php

declare(strict_types=1);

namespace iikiti\CMS\Authentication;

/**
 * Shared Symfony Passport attribute keys used by interactive primary
 * authenticators (such as passwordless Passkeys and Enterprise SSO) to
 * communicate MFA satisfaction and RFC 8176 authentication proofs to
 * {@see \iikiti\CMS\Authentication\Event\Subscriber\AuthenticationTokenSubscriber}.
 */
final class AuthPassportAttributes
{
	/**
	 * Marks a {@see \Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport}
	 * as an interactive browser login rather than a stateless API token.
	 */
	public const string INTERACTIVE_AUTH = 'iikiti.interactive_auth';

	/**
	 * Indicates that the primary interactive authenticator already satisfied
	 * the user's MFA requirement (e.g., user-verified Passkey or IdP-asserted MFA).
	 */
	public const string MFA_SATISFIED_BY_PRIMARY = 'iikiti.mfa_satisfied_by_primary';

	/**
	 * RFC 8176 authentication method proof timestamps (`array<string, int>`)
	 * to attach to the authenticated security token.
	 */
	public const string AUTH_PROOFS = 'iikiti.auth_proofs';
}
