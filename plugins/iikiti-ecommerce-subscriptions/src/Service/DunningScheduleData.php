<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

use iikiti\Extension\EcommerceSubscriptions\Entity\DunningSchedule;

/**
 * Immutable resolved dunning schedule DTO.
 */
final readonly class DunningScheduleData
{
	/**
	 * @param list<array{stepNumber: int, delayHours: int, emailSenderKey: string|null, subjectOverride: string|null, sendCardUpdateLink: bool}> $steps
	 */
	public function __construct(
		public ?int $scheduleId,
		public string $name,
		public int $gracePeriodHours,
		public string $exhaustionAction,
		public string $hardDeclinePolicy,
		public bool $smartRetryEnabled,
		public ?int $quietHoursStart,
		public ?int $quietHoursEnd,
		public array $steps,
	) {
	}

	public function getMaxAttempts(): int
	{
		return max(1, \count($this->steps));
	}

	/**
	 * @return array{stepNumber: int, delayHours: int, emailSenderKey: string|null, subjectOverride: string|null, sendCardUpdateLink: bool}|null
	 */
	public function getStep(int $stepNumber): ?array
	{
		foreach ($this->steps as $step) {
			if ($step['stepNumber'] === $stepNumber) {
				return $step;
			}
		}

		return null;
	}

	public static function builtinDefault(): self
	{
		// Grace window (360h / 15d) leaves a 72h buffer after the final step delay (288h / 12d) so
		// jitter plus weekend-to-Monday shifting (~65h worst case) never drops the final warning email.
		return new self(
			scheduleId: null,
			name: 'Default Dunning Schedule',
			gracePeriodHours: 360,
			exhaustionAction: DunningSchedule::EXHAUSTION_EXPIRE,
			hardDeclinePolicy: DunningSchedule::HARD_DECLINE_SKIP_KEEP_GRACE,
			smartRetryEnabled: true,
			quietHoursStart: null,
			quietHoursEnd: null,
			steps: [
				['stepNumber' => 1, 'delayHours' => 24, 'emailSenderKey' => 'ecommerce.subscription_renewal_failed', 'subjectOverride' => null, 'sendCardUpdateLink' => true],
				['stepNumber' => 2, 'delayHours' => 72, 'emailSenderKey' => 'ecommerce.subscription_dunning_reminder', 'subjectOverride' => null, 'sendCardUpdateLink' => true],
				['stepNumber' => 3, 'delayHours' => 168, 'emailSenderKey' => 'ecommerce.subscription_dunning_reminder', 'subjectOverride' => null, 'sendCardUpdateLink' => true],
				['stepNumber' => 4, 'delayHours' => 288, 'emailSenderKey' => 'ecommerce.subscription_dunning_final_warning', 'subjectOverride' => null, 'sendCardUpdateLink' => true],
			],
		);
	}
}
