<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

/**
 * Decision returned by CheckoutPreOrderGateInterface before Order creation
 * or inventory reservation.
 */
final readonly class CheckoutGateResult
{
	public const string DECISION_ALLOW = 'allow';
	public const string DECISION_HOLD_PENDING_APPROVAL = 'hold_pending_approval';
	public const string DECISION_DENY = 'deny';

	/**
	 * @param array<string, mixed> $payload
	 */
	private function __construct(
		public string $decision,
		public int $httpStatus = 200,
		public ?string $errorCode = null,
		public ?string $message = null,
		public array $payload = [],
	) {
	}

	public static function allow(): self
	{
		return new self(self::DECISION_ALLOW);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public static function holdPendingApproval(array $payload, string $message = 'Order requires company approval.'): self
	{
		return new self(self::DECISION_HOLD_PENDING_APPROVAL, 202, 'approval_required', $message, $payload);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public static function deny(string $errorCode, string $message, int $httpStatus = 409, array $payload = []): self
	{
		return new self(self::DECISION_DENY, $httpStatus, $errorCode, $message, $payload);
	}
}
