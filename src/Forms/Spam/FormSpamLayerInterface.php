<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Spam;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.forms.spam_layer')]
interface FormSpamLayerInterface
{
	public function getKey(): string;

	public function getPriority(): int;

	public function evaluate(FormSpamContext $context): FormSpamLayerResult;
}
