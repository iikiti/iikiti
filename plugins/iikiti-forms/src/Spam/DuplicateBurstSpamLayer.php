<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerDescriptorInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\Extension\Forms\Repository\FormSubmissionRepository;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class DuplicateBurstSpamLayer implements FormSpamLayerInterface, FormSpamLayerDescriptorInterface
{
	public function __construct(
		private FormSubmissionRepository $submissions,
		#[Autowire(service: 'cache.app')]
		private ?CacheItemPoolInterface $cache = null,
	) {
	}

	public static function buildEphemeralCacheKey(int $siteId, string $formSlug, string $contentHash): string
	{
		$safeSlug = preg_replace('/[^a-zA-Z0-9._-]/', '_', $formSlug) ?? 'form';

		return sprintf('forms.dup.%d.%s.%s', $siteId, $safeSlug, hash('sha256', $contentHash));
	}

	#[\Override]
	public function getKey(): string
	{
		return 'duplicate_burst';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 80;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Duplicate Burst Detection';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Flags repeated identical submissions sent within a short time window.';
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
		if (false === ($context->formSpamConfig['duplicateCheckEnabled'] ?? true) || null === $context->contentHash || '' === $context->contentHash) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$window = is_numeric($context->formSpamConfig['duplicateWindowSeconds'] ?? null) ? (int) $context->formSpamConfig['duplicateWindowSeconds'] : 600;

		// Programmatic/ephemeral forms (formId === 0) are not persisted to form_submissions.
		// Perform a strictly read-only cache lookup here; callers record the fingerprint
		// only after spam screening and persistence succeed so failed retries are not poisoned.
		if (0 === $context->formId) {
			if (null === $this->cache) {
				return FormSpamLayerResult::pass($this->getKey());
			}
			$cacheKey = self::buildEphemeralCacheKey($context->siteId, $context->formSlug, $context->contentHash);
			if ($this->cache->hasItem($cacheKey)) {
				return new FormSpamLayerResult(
					layer: $this->getKey(),
					action: FormSpamLayerResult::ACTION_FLAG_SPAM,
					score: 40,
					code: 'duplicate_submission',
					detail: sprintf('Matched identical ephemeral submission within %ds.', $window),
					firewallStrikeWeight: 1,
				);
			}

			return FormSpamLayerResult::pass($this->getKey());
		}

		$count = $this->submissions->countRecentByContentHash($context->siteId, $context->contentHash, $window);
		if ($count > 0) {
			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_FLAG_SPAM,
				score: 40,
				code: 'duplicate_submission',
				detail: sprintf('Matched %d identical submission(s) within %ds.', $count, $window),
				firewallStrikeWeight: 1,
			);
		}

		return FormSpamLayerResult::pass($this->getKey());
	}
}
