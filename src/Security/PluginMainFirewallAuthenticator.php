<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Profiler\ProfilerTimer;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;

/**
 * Delegates `main` firewall authentication requests to plugin-contributed
 * authenticators tagged with `iikiti.main_firewall_authenticator`.
 */
final class PluginMainFirewallAuthenticator extends AbstractAuthenticator
{
	private const string REQUEST_ATTR = '_iikiti_active_plugin_authenticator';

	/**
	 * @param iterable<AuthenticatorInterface> $authenticators
	 */
	public function __construct(
		#[AutowireIterator('iikiti.main_firewall_authenticator')]
		private readonly iterable $authenticators = [],
		private readonly ?ProfilerTimer $timer = null,
	) {
	}

	public function supports(Request $request): bool
	{
		$check = function () use ($request): bool {
			foreach ($this->authenticators as $authenticator) {
				if (true === $authenticator->supports($request)) {
					$request->attributes->set(self::REQUEST_ATTR, $authenticator);

					return true;
				}
			}

			return false;
		};

		return null !== $this->timer ?
			$this->timer->measure('iikiti.firewall.plugin_authenticators', $check, 'security') :
			$check();
	}

	public function authenticate(Request $request): Passport
	{
		$delegate = $this->resolveDelegate($request);

		return $delegate->authenticate($request);
	}

	public function createToken(Passport $passport, string $firewallName): TokenInterface
	{
		return parent::createToken($passport, $firewallName);
	}

	public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
	{
		$delegate = $this->resolveDelegate($request);

		return $delegate->onAuthenticationSuccess($request, $token, $firewallName);
	}

	public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
	{
		$delegate = $this->resolveDelegate($request);

		return $delegate->onAuthenticationFailure($request, $exception);
	}

	private function resolveDelegate(Request $request): AuthenticatorInterface
	{
		$delegate = $request->attributes->get(self::REQUEST_ATTR);
		if ($delegate instanceof AuthenticatorInterface) {
			return $delegate;
		}
		foreach ($this->authenticators as $authenticator) {
			if (true === $authenticator->supports($request)) {
				return $authenticator;
			}
		}

		throw new \LogicException('No plugin main-firewall authenticator matched the request.');
	}
}
