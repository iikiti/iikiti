<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Authentication;

use iikiti\CMS\Authentication\AuthPassportAttributes;
use iikiti\CMS\Authentication\Enum\ConfigurationTypeEnum;
use iikiti\CMS\Authentication\Event\Subscriber\AuthenticationTokenSubscriber;
use iikiti\CMS\Authentication\MfaConfigurationServiceInterface;
use iikiti\CMS\Authentication\MfaPreferenceResolver;
use iikiti\CMS\Authentication\Token\AuthenticationToken;
use iikiti\CMS\Entity\Object\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\AuthenticationTokenCreatedEvent;

final class InteractiveAuthTokenSubscriberTest extends TestCase
{
	public function testPropagatesAuthProofsAndSkipsMfaWhenSatisfiedByPrimary(): void
	{
		$subscriber = $this->createSubscriberWithMfaEnabled();
		$user = self::createStub(User::class);
		$user->method('getUserIdentifier')->willReturn('alice');
		$user->method('getRoles')->willReturn(['ROLE_USER']);

		$passport = new SelfValidatingPassport(new UserBadge('alice', static fn () => $user));
		$passport->setAttribute(AuthPassportAttributes::INTERACTIVE_AUTH, true);
		$passport->setAttribute(AuthPassportAttributes::MFA_SATISFIED_BY_PRIMARY, true);
		$now = time();
		$passport->setAttribute(AuthPassportAttributes::AUTH_PROOFS, [
			AuthenticationMethod::HARDWARE_KEY => $now,
			AuthenticationMethod::USER_PRESENCE => $now,
			AuthenticationMethod::MULTIPLE_FACTORS => $now,
		]);

		$token = new PostAuthenticationToken($user, 'main', ['ROLE_USER']);
		$event = new AuthenticationTokenCreatedEvent($token, $passport);

		$subscriber->onAuthenticationTokenCreated($event);

		self::assertSame($token, $event->getAuthenticatedToken());
		self::assertSame($now, $token->getAuthenticationProofs()[AuthenticationMethod::HARDWARE_KEY] ?? null);
		self::assertSame($now, $token->getAuthenticationProofs()[AuthenticationMethod::MULTIPLE_FACTORS] ?? null);
	}

	public function testWrapsInteractiveSelfValidatingPassportWhenMfaNotSatisfied(): void
	{
		$subscriber = $this->createSubscriberWithMfaEnabled();
		$user = self::createStub(User::class);
		$user->method('getUserIdentifier')->willReturn('bob');
		$user->method('getRoles')->willReturn(['ROLE_USER']);

		$passport = new SelfValidatingPassport(new UserBadge('bob', static fn () => $user));
		$passport->setAttribute(AuthPassportAttributes::INTERACTIVE_AUTH, true);
		$passport->setAttribute(AuthPassportAttributes::MFA_SATISFIED_BY_PRIMARY, false);

		$token = new PostAuthenticationToken($user, 'main', ['ROLE_USER']);
		$event = new AuthenticationTokenCreatedEvent($token, $passport);

		$subscriber->onAuthenticationTokenCreated($event);

		self::assertInstanceOf(AuthenticationToken::class, $event->getAuthenticatedToken());
		self::assertFalse($event->getAuthenticatedToken()->isAuthenticated());
	}

	private function createSubscriberWithMfaEnabled(): AuthenticationTokenSubscriber
	{
		$configService = new class implements MfaConfigurationServiceInterface {
			public function getMultifactorPreferences(ConfigurationTypeEnum $type, UserInterface $user): array
			{
				return ConfigurationTypeEnum::USER === $type
					? ['enabled' => true, 'methods' => ['totp']]
					: [];
			}

			public function setMultifactorPreferences(ConfigurationTypeEnum $type, array $preferences): void
			{
			}
		};

		return new AuthenticationTokenSubscriber(new MfaPreferenceResolver($configService));
	}
}
