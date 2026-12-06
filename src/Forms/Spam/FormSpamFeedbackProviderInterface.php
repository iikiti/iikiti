<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Spam;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extensible contract for spam plugins (e.g., Akismet) to receive asynchronous
 * spam/ham feedback when an administrator marks or unmarks a submission as spam.
 */
#[AutoconfigureTag('iikiti.forms.spam_feedback_provider')]
interface FormSpamFeedbackProviderInterface
{
	public function getKey(): string;

	public function reportSpam(FormSpamFeedbackContext $context): void;

	public function reportHam(FormSpamFeedbackContext $context): void;
}
