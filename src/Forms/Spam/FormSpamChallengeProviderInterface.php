<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Spam;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Allows plugins (e.g., iikiti-captcha) to advertise public frontend challenge
 * widget configuration in `/api/forms/public/{slug}/bootstrap`.
 */
#[AutoconfigureTag('iikiti.forms.spam_challenge_provider')]
interface FormSpamChallengeProviderInterface
{
	/**
	 * @param array<string,mixed> $formSpamConfig
	 *
	 * @return array<string,mixed>|null
	 */
	public function getClientDescriptor(int $siteId, array $formSpamConfig): ?array;
}
