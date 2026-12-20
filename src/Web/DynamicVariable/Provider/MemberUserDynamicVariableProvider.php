<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable\Provider;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Web\DynamicVariable\ContextAwareDynamicVariableProviderInterface;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableContext;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableDefinition;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolutionResult;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Provides strictly allowlisted `{{user.*}}` member portal dynamic variables.
 *
 * Security invariants:
 * - Never exposes passwords, MFA secrets, tokens, or arbitrary DbObject properties.
 * - In `deliveryMode`, resolves to `''` and never reads session/user state.
 * - In SSR, ALWAYS returns `cacheable: false` (`dynamic_var_user`) whenever any
 *   `user.*` token is requested (even for anonymous visitors).
 * - Gates non-empty values on a non-null security token AND
 *   {@see MfaAuthenticationGate::allowsFullyAuthenticatedUser()}.
 */
final readonly class MemberUserDynamicVariableProvider implements ContextAwareDynamicVariableProviderInterface
{
	public function __construct(
		private ?TokenStorageInterface $tokenStorage = null,
		private ?MfaAuthenticationGate $mfaGate = null,
	) {
	}

	public function getNamespace(): string
	{
		return 'user';
	}

	public function definitionsForSite(?Site $site): array
	{
		return [
			new DynamicVariableDefinition('user', 'display_name', 'Member Display Name', 'Member User', 'Authenticated member display name (uncacheable)', ['plain']),
			new DynamicVariableDefinition('user', 'first_name', 'Member First Name', 'Member User', 'Authenticated member first name (uncacheable)', ['plain']),
			new DynamicVariableDefinition('user', 'username', 'Member Username', 'Member User', 'Authenticated member username (uncacheable)', ['plain']),
			new DynamicVariableDefinition('user', 'email', 'Member Email', 'Member User', 'Authenticated member primary email (uncacheable)', ['plain']),
			new DynamicVariableDefinition('user', 'locale', 'Member Locale', 'Member User', 'Authenticated member preferred locale (uncacheable)', ['plain']),
			new DynamicVariableDefinition('user', 'timezone', 'Member Timezone', 'Member User', 'Authenticated member timezone (uncacheable)', ['plain']),
		];
	}

	public function resolveBatch(array $requests, ?Site $site): DynamicVariableResolutionResult
	{
		return $this->resolveBatchWithContext($requests, new DynamicVariableContext(site: $site));
	}

	public function resolveBatchWithContext(array $requests, DynamicVariableContext $context): DynamicVariableResolutionResult
	{
		if ([] === $requests) {
			return new DynamicVariableResolutionResult();
		}

		// Headless Delivery API never resolves session-bound member tokens.
		if ($context->deliveryMode) {
			$values = [];
			foreach ($requests as $req) {
				$values[$req['token']] = '';
			}

			return new DynamicVariableResolutionResult(
				values: $values,
				htmlTokens: [],
				cacheTags: [],
				cacheable: true,
			);
		}

		$user = $this->resolveAuthenticatedUser($context);
		$values = [];
		foreach ($requests as $req) {
			$values[$req['token']] = null !== $user ? $this->readAllowlistedField($user, $req['key']) : '';
		}

		// Always mark SSR responses containing any `user.*` token uncacheable.
		return new DynamicVariableResolutionResult(
			values: $values,
			htmlTokens: [],
			cacheTags: [],
			cacheable: false,
			uncacheableReason: 'dynamic_var_user',
		);
	}

	private function resolveAuthenticatedUser(DynamicVariableContext $context): ?User
	{
		if ($context->user instanceof User) {
			return $context->user;
		}

		// Short-circuit on null token so anonymous requests never start a PHP session.
		if (null === $this->tokenStorage) {
			return null;
		}
		$token = $this->tokenStorage->getToken();
		if (null === $token) {
			return null;
		}
		$user = $token->getUser();
		if (!$user instanceof User) {
			return null;
		}
		if (null !== $this->mfaGate && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return null;
		}

		return $user;
	}

	private function readAllowlistedField(User $user, string $key): string
	{
		return match ($key) {
			'display_name' => $this->readDisplayName($user),
			'first_name' => $this->readFirstName($user),
			'username' => $user->getUsername() ?? '',
			'email' => $this->readPrimaryEmail($user),
			'locale' => $user->getPreferredLocale()?->getTag() ?? '',
			'timezone' => null !== $user->getTimeZone() ? (string) $user->getTimeZone() : '',
			default => '',
		};
	}

	private function readDisplayName(User $user): string
	{
		foreach (['display_name', 'full_name', 'name'] as $propName) {
			$val = $this->readNonSecretScalar($user, $propName);
			if ('' !== $val) {
				return $val;
			}
		}

		return $user->getUsername() ?? '';
	}

	private function readFirstName(User $user): string
	{
		$val = $this->readNonSecretScalar($user, 'first_name');
		if ('' !== $val) {
			return $val;
		}
		$display = $this->readDisplayName($user);
		if ('' === $display) {
			return '';
		}
		$parts = preg_split('/\s+/', $display);

		return is_array($parts) ? $parts[0] : $display;
	}

	private function readNonSecretScalar(User $user, string $propertyName): string
	{
		foreach ($user->getProperties() as $prop) {
			if ($prop->getName() !== $propertyName) {
				continue;
			}
			if ($prop->isSecret()) {
				return '';
			}
			$val = $prop->getValue();

			return is_scalar($val) ? trim((string) $val) : '';
		}

		return '';
	}

	private function readPrimaryEmail(User $user): string
	{
		$emails = $user->getEmails();
		if (is_array($emails)) {
			foreach ($emails as $email) {
				if ('' !== trim($email)) {
					return trim($email);
				}
			}
		}

		return '';
	}
}
