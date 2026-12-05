<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched before and after a CAPTCHA provider evaluates a submission score/token.
 */
final class CaptchaScoreEvent extends Event
{
	public const BEFORE = 'iikiti.forms.captcha_score.before';
	public const AFTER = 'iikiti.forms.captcha_score.after';

	/**
	 * @param list<string>        $errorCodes
	 * @param array<string,mixed> $rawMeta
	 */
	public function __construct(
		public readonly int $siteId,
		public readonly string $formSlug,
		public readonly string $provider,
		public bool $passed,
		public ?float $score = null,
		public float $threshold = 0.5,
		public array $errorCodes = [],
		public array $rawMeta = [],
	) {
	}
}
