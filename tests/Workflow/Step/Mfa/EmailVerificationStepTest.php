<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Workflow\Step\Mfa;

use iikiti\CMS\Authentication\Mail\MfaCodeMailerInterface;
use iikiti\Extension\MfaEmail\Step\EmailVerificationStep;
use iikiti\Extension\MfaEmail\Strategy\EmailTokenStrategy;
use PHPUnit\Framework\TestCase;

final class EmailVerificationStepTest extends TestCase
{
	public function testPrepareIssuesChallengeOnce(): void
	{
		$capturedCode = null;
		$mailer = $this->createMock(MfaCodeMailerInterface::class);
		$mailer->expects($this->once())->method('sendCode')->willReturnCallback(
			function (string $email, string $code) use (&$capturedCode): void {
				$capturedCode = $code;
			}
		);

		$step = new EmailVerificationStep(new EmailTokenStrategy(), $mailer, 'jane@example.com');

		$prepared = $step->prepare([]);

		self::assertArrayHasKey(EmailVerificationStep::CHALLENGE_KEY, $prepared);
		self::assertArrayHasKey(EmailVerificationStep::ISSUED_AT_KEY, $prepared);
		self::assertIsString($capturedCode);

		self::assertSame([], $step->prepare($prepared));
	}

	public function testValidateAcceptsCorrectCode(): void
	{
		$step = new EmailVerificationStep(new EmailTokenStrategy(), $this->createCapturingMailer($capturedCode), 'jane@example.com');
		$context = $step->prepare([]);

		self::assertIsString($capturedCode);
		self::assertTrue($step->validate($context + ['code' => $capturedCode]));
	}

	public function testValidateRejectsWrongCode(): void
	{
		$step = new EmailVerificationStep(new EmailTokenStrategy(), $this->createCapturingMailer($capturedCode), 'jane@example.com');
		$context = $step->prepare([]);

		self::assertIsString($capturedCode);
		$wrong = '000000' === $capturedCode ? '111111' : '000000';

		self::assertFalse($step->validate($context + ['code' => $wrong]));
	}

	public function testValidateRejectsExpiredChallenge(): void
	{
		$step = new EmailVerificationStep(new EmailTokenStrategy(), $this->createCapturingMailer($capturedCode), 'jane@example.com');
		$context = $step->prepare([]);
		$context[EmailVerificationStep::ISSUED_AT_KEY] = time() - 1000;

		self::assertIsString($capturedCode);
		self::assertFalse($step->validate($context + ['code' => $capturedCode]));
	}

	public function testPrepareReissuesExpiredChallenge(): void
	{
		$step = new EmailVerificationStep(new EmailTokenStrategy(), $this->createCapturingMailer($capturedCode), 'jane@example.com');
		$context = $step->prepare([]);
		$originalHash = $context[EmailVerificationStep::CHALLENGE_KEY];
		$context[EmailVerificationStep::ISSUED_AT_KEY] = time() - 1000;

		$reissued = $step->prepare($context);

		self::assertArrayHasKey(EmailVerificationStep::CHALLENGE_KEY, $reissued);
		self::assertNotSame($originalHash, $reissued[EmailVerificationStep::CHALLENGE_KEY]);
	}

	public function testProcessMarksEmailVerified(): void
	{
		$step = new EmailVerificationStep(new EmailTokenStrategy(), $this->createCapturingMailer($capturedCode), 'jane@example.com');

		self::assertSame(['email_verified' => true], $step->process([], []));
	}

	/**
	 * @param string|null $capturedCode Receives the plain code passed to the mailer
	 */
	private function createCapturingMailer(?string &$capturedCode): MfaCodeMailerInterface
	{
		$mailer = self::createStub(MfaCodeMailerInterface::class);
		$mailer->method('sendCode')->willReturnCallback(
			function (string $email, string $code) use (&$capturedCode): void {
				$capturedCode = $code;
			}
		);

		return $mailer;
	}
}
