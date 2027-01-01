<?php

declare(strict_types=1);

namespace iikiti\CMS\Authentication\Event\Subscriber;

use iikiti\CMS\Authentication\AuthPassportAttributes;
use iikiti\CMS\Authentication\MfaPreferenceResolver;
use iikiti\CMS\Authentication\Token\AuthenticationToken;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\AuthenticationTokenCreatedEvent;

/**
 * Places a multi-factor proxy token in front of the login token.
 *
 * When the authenticated user must complete a multi-factor challenge, the
 * real token is wrapped in an {@see AuthenticationToken} that reports itself
 * as unauthenticated until the challenge succeeds.
 */
class AuthenticationTokenSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private readonly MfaPreferenceResolver $preferenceResolver,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			AuthenticationTokenCreatedEvent::class => 'onAuthenticationTokenCreated',
		];
	}

	public function onAuthenticationTokenCreated(AuthenticationTokenCreatedEvent $event): void
	{
		$passport = $event->getPassport();
		$token = $event->getAuthenticatedToken();

		// Propagate RFC 8176 authentication proofs from the passport onto the
		// token before any early return (e.g. passwordless Passkey or SSO).
		$passportProofs = $passport->getAttribute(AuthPassportAttributes::AUTH_PROOFS);
		if ($token instanceof AbstractToken && \is_array($passportProofs) && [] !== $passportProofs) {
			$normalizedProofs = [];
			foreach ($passportProofs as $method => $timestamp) {
				if (\is_string($method) && \is_int($timestamp)) {
					$normalizedProofs[$method] = $timestamp;
				}
			}
			if ([] !== $normalizedProofs) {
				$token->setAuthenticationProofs($normalizedProofs);
			}
		}

		// Non-interactive credential-less authentication (for example the
		// stateless API token authenticator) keeps its token. Interactive
		// SelfValidatingPassports (Passkey / SSO) opt into MFA evaluation via
		// INTERACTIVE_AUTH and only skip MFA when MFA_SATISFIED_BY_PRIMARY is true.
		if ($passport instanceof SelfValidatingPassport) {
			if (true !== $passport->getAttribute(AuthPassportAttributes::INTERACTIVE_AUTH)) {
				return;
			}
			if (true === $passport->getAttribute(AuthPassportAttributes::MFA_SATISFIED_BY_PRIMARY)) {
				return;
			}
		}

		$user = $token->getUser();

		if (null === $user || $token instanceof AuthenticationToken) {
			return;
		}

		$configuration = $this->preferenceResolver->resolve($user);
		if ((!$configuration->isRequiredByPolicy() && !$configuration->isEnabled()) || [] === $configuration->getEnabledMethods()) {
			return;
		}

		$mfaToken = new AuthenticationToken($token->getRoleNames());
		$mfaToken->setAssociatedToken($token);

		$event->setAuthenticatedToken($mfaToken);
	}
}
