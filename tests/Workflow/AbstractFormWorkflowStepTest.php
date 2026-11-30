<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Workflow;

use iikiti\CMS\Workflow\Step\AbstractFormWorkflowStep;
use iikiti\Extension\MfaEmail\Form\EmailVerificationFormType;
use PHPUnit\Framework\TestCase;

final class AbstractFormWorkflowStepTest extends TestCase
{
	public function testDefaults(): void
	{
		$step = new class extends AbstractFormWorkflowStep {
			public function __construct()
			{
				parent::__construct('email', 'Email', EmailVerificationFormType::class);
			}
		};

		self::assertSame(EmailVerificationFormType::class, $step->getFormType());
		self::assertSame([], $step->getFormOptions([]));
		self::assertSame([], $step->prepare([]));
		self::assertTrue($step->validate([]));
		self::assertSame(['code' => '123456'], $step->process(['code' => '123456'], []));
	}
}
