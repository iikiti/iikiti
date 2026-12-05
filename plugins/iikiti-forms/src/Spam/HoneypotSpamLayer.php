<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;

final readonly class HoneypotSpamLayer implements FormSpamLayerInterface
{
	public const DEFAULT_FIELD = '_hp_website';

	#[\Override]
	public function getKey(): string
	{
		return 'honeypot';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 100;
	}

	#[\Override]
	public function evaluate(FormSpamContext $context): FormSpamLayerResult
	{
		if (false === ($context->formSpamConfig['honeypotEnabled'] ?? true)) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$fieldName = is_string($context->formSpamConfig['honeypotField'] ?? null) && '' !== trim($context->formSpamConfig['honeypotField']) ?
			trim($context->formSpamConfig['honeypotField']) :
			self::DEFAULT_FIELD;

		$val = $context->request->request->get($fieldName);
		if (null === $val && is_array($json = json_decode($context->request->getContent(), true))) {
			$val = $json[$fieldName] ?? null;
		}
		if (is_scalar($val) && '' !== trim((string) $val)) {
			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_REJECT,
				score: 100,
				code: 'honeypot_filled',
				detail: 'Honeypot field was populated.',
				firewallStrikeWeight: 2,
				silentReject: true,
				httpStatus: 200,
			);
		}

		return FormSpamLayerResult::pass($this->getKey());
	}
}
