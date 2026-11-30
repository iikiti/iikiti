<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Authentication\Strategy;

use iikiti\CMS\Authentication\ChallengeInterface;
use iikiti\Extension\MfaEmail\Strategy\EmailTokenStrategy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class EmailTokenStrategyTest extends TestCase
{
	public function testGenerateSecretIsSixDigits(): void
	{
		self::assertMatchesRegularExpression('/^\d{6}$/', (new EmailTokenStrategy())->generateSecret());
	}

	public function testChallengeHashesSecretAndValidatesCorrectCode(): void
	{
		$strategy = new EmailTokenStrategy();
		$secret = $strategy->generateSecret();
		$challenge = $strategy->generateChallenge($secret);

		self::assertInstanceOf(ChallengeInterface::class, $challenge);
		self::assertNotSame($secret, $challenge->get());
		self::assertCount(0, $strategy->validateChallenge($challenge, $secret));
	}

	public function testWrongCodeIsRejected(): void
	{
		$strategy = new EmailTokenStrategy();
		$secret = $strategy->generateSecret();
		$challenge = $strategy->generateChallenge($secret);
		$wrong = '000000' === $secret ? '111111' : '000000';

		self::assertGreaterThan(0, count($strategy->validateChallenge($challenge, $wrong)));
	}

	public function testEmptySecretIsRejected(): void
	{
		$this->expectException(AuthenticationException::class);

		(new EmailTokenStrategy())->generateChallenge('');
	}

	public function testEmptyInputIsRejected(): void
	{
		$strategy = new EmailTokenStrategy();
		$challenge = $strategy->generateChallenge($strategy->generateSecret());

		self::assertGreaterThan(0, count($strategy->validateChallenge($challenge, '')));
	}
}
