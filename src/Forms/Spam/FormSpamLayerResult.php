<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Spam;

final readonly class FormSpamLayerResult
{
	public const ACTION_PASS = 'pass';
	public const ACTION_FLAG_SPAM = 'flag_spam';
	public const ACTION_REJECT = 'reject';

	/**
	 * @param 'pass'|'flag_spam'|'reject' $action
	 */
	public function __construct(
		public string $layer,
		public string $action = self::ACTION_PASS,
		public int $score = 0,
		public string $code = '',
		public string $detail = '',
		public int $firewallStrikeWeight = 0,
		public bool $silentReject = false,
		public int $httpStatus = 422,
	) {
	}

	public static function pass(string $layer): self
	{
		return new self(layer: $layer, action: self::ACTION_PASS);
	}

	/** @return array<string,mixed> */
	public function toSignalArray(): array
	{
		return [
			'layer' => $this->layer,
			'action' => $this->action,
			'score' => $this->score,
			'code' => $this->code,
			'detail' => $this->detail,
		];
	}
}
