<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaTotp\Strategy;

use iikiti\CMS\Authentication\Challenge;
use iikiti\CMS\Authentication\ChallengeInterface;
use iikiti\CMS\Authentication\Strategy\AbstractOtpTokenStrategy;
use OTPHP\OTPInterface;
use OTPHP\TOTP;
use OTPHP\TOTPInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Time-based one-time passwords (RFC 6238).
 */
class TotpTokenStrategy extends AbstractOtpTokenStrategy
{
	private const int REPLAY_TTL_SECONDS = 90;

	public function __construct(
		#[Autowire(service: 'cache.app')]
		private readonly ?CacheItemPoolInterface $cache = null,
	) {
	}

	/**
	 * @return ChallengeInterface<TOTPInterface>
	 */
	public function generateChallenge(
		#[\SensitiveParameter]
		string $secret,
	): ChallengeInterface {
		if ('' === $secret) {
			throw new AuthenticationException('Invalid secret.');
		}

		return new Challenge(TOTP::createFromSecret($secret));
	}

	/**
	 * @param ChallengeInterface<mixed> $challenge
	 */
	public function issueChallenge(
		ChallengeInterface $challenge,
	): void {
	}

	/**
	 * @param ChallengeInterface<mixed> $challenge
	 *
	 * @return array<int,\Exception>
	 */
	public function validateChallenge(
		ChallengeInterface $challenge,
		#[\SensitiveParameter]
		string $userInput,
	): array {
		if ('' === $userInput) {
			return [new AuthenticationException('Invalid challenge or secret.')];
		}

		$otp = $challenge->get();
		if (!$otp instanceof TOTPInterface) {
			return [new AuthenticationException('Invalid challenge.')];
		}

		$errors = [];
		$normalizedInput = trim($userInput);
		if ('' === $normalizedInput || false === $otp->verify($normalizedInput)) {
			$errors[] = new AuthenticationException('Challenge is incorrect.');

			return $errors;
		}

		if (null !== $this->cache) {
			$replayKey = 'iikiti_totp_used_'.hash_hmac('sha256', $normalizedInput, $otp->getSecret());
			$item = $this->cache->getItem($replayKey);
			if ($item->isHit()) {
				$errors[] = new AuthenticationException('Challenge has already been used.');

				return $errors;
			}
			$item->set(true);
			$item->expiresAfter(self::REPLAY_TTL_SECONDS);
			$this->cache->save($item);
		}

		return $errors;
	}

	public function generateSecret(): string
	{
		return $this->generateGetOtp()->getSecret();
	}

	public function generateGetOtp(): OTPInterface
	{
		return TOTP::generate();
	}
}
