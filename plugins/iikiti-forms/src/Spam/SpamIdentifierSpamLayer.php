<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerDescriptorInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\CMS\Forms\Spam\FormSpamPayloadExtractor;

/**
 * Flags submissions whose email address or phone number matches a previous
 * spam submission or manually blocked spam identifier on the same site.
 */
final readonly class SpamIdentifierSpamLayer implements FormSpamLayerInterface, FormSpamLayerDescriptorInterface
{
	public function __construct(
		private FormSpamIdentifierService $identifierService,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'known_spam_identifiers';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 70;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Known Spam Emails & Phones';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Matches normalized email addresses and phone numbers against HMAC-hashed identifiers from previous spam entries.';
	}

	#[\Override]
	public function isRemote(): bool
	{
		return false;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-forms';
	}

	#[\Override]
	public function isConfiguredForSite(int $siteId): bool
	{
		return true;
	}

	#[\Override]
	public function evaluate(FormSpamContext $context): FormSpamLayerResult
	{
		if (false === ($context->formSpamConfig['knownSpammerCheckEnabled'] ?? true)) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$emails = FormSpamPayloadExtractor::extractEmails($context->normalizedPayload, $context->fieldsSchema);
		$phones = FormSpamPayloadExtractor::extractPhones($context->normalizedPayload, $context->fieldsSchema);
		if ([] === $emails && [] === $phones) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$matches = $this->identifierService->findMatches($context->siteId, $emails, $phones);
		if ([] === $matches) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$kinds = array_values(array_unique(array_map(static fn (array $m): string => $m['kind'], $matches)));
		$score = is_numeric($context->formSpamConfig['knownSpammerScore'] ?? null) ?
			max(1, (int) $context->formSpamConfig['knownSpammerScore']) :
			60;

		return new FormSpamLayerResult(
			layer: $this->getKey(),
			action: FormSpamLayerResult::ACTION_FLAG_SPAM,
			score: $score,
			code: 'known_spam_identifier',
			detail: sprintf('Matched previous spam %s.', implode(' and ', $kinds)),
			firewallStrikeWeight: 1,
		);
	}
}
