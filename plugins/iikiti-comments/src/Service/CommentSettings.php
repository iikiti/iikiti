<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\Comments\CommentsBundle;

/**
 * Normalizes and persists per-site configuration for the iikiti-comments plugin
 * under Site::getConfiguration()->getPluginConfiguration('iikiti-comments').
 */
final readonly class CommentSettings
{
	public const MODERATION_MODERATE_ALL = 'moderate_all';
	public const MODERATION_REQUIRE_PRIOR_APPROVAL = 'require_prior_approval';
	public const MODERATION_AUTO_APPROVE = 'auto_approve';

	/** @var list<string> */
	public const MODERATION_MODES = [
		self::MODERATION_MODERATE_ALL,
		self::MODERATION_REQUIRE_PRIOR_APPROVAL,
		self::MODERATION_AUTO_APPROVE,
	];

	/**
	 * @return array<string, mixed>
	 */
	public function getDefaults(): array
	{
		return [
			'allowedObjectTypes' => [],
			'requireLogin' => false,
			'autoCloseAfterDays' => null,
			'moderationMode' => self::MODERATION_MODERATE_ALL,
			'requirePriorApproval' => false,
			'threadingEnabled' => true,
			'maxThreadDepth' => 3,
			'allowAuthorUrl' => false,
			'maxBodyLength' => 5000,
			'allowUserDelete' => true,
			'allowUserEdit' => false,
			'userEditWindowMinutes' => 15,
			'remoderateOnEdit' => true,
			// Form & spam protection feature toggles (every feature individually disableable)
			'honeypotEnabled' => true,
			'honeypotField' => '_hp_website',
			'timeTrapEnabled' => true,
			'minSubmitSeconds' => 2,
			'duplicateCheckEnabled' => true,
			'duplicateWindowSeconds' => 600,
			'contentHeuristicsEnabled' => true,
			'maxLinks' => 3,
			'blockedKeywords' => [],
			'captchaEnabled' => true,
			'rateLimitEnabled' => true,
			'firewallStrikesEnabled' => true,
			'spamThreshold' => 50,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getForSite(Site $site): array
	{
		$raw = (array) $site->getConfiguration()->getPluginConfiguration(CommentsBundle::PLUGIN_SLUG);

		return $this->normalize($raw);
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function saveForSite(Site $site, array $input): array
	{
		$normalized = $this->normalize(array_merge($this->getForSite($site), $input));
		$site->getConfiguration()->setPluginConfiguration(CommentsBundle::PLUGIN_SLUG, $normalized);

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $raw
	 *
	 * @return array<string, mixed>
	 */
	public function normalize(array $raw): array
	{
		$defaults = $this->getDefaults();

		$allowedTypes = [];
		if (is_array($raw['allowedObjectTypes'] ?? null)) {
			foreach ($raw['allowedObjectTypes'] as $type) {
				if (is_string($type) && '' !== trim($type)) {
					$allowedTypes[] = strtolower(trim($type));
				}
			}
		}
		$allowedTypes = array_values(array_unique($allowedTypes));

		$autoClose = $raw['autoCloseAfterDays'] ?? $defaults['autoCloseAfterDays'];
		$autoCloseDays = (is_numeric($autoClose) && (int) $autoClose > 0) ? (int) $autoClose : null;

		$moderationModeProvided = is_string($raw['moderationMode'] ?? null);
		$moderationMode = $moderationModeProvided ? $raw['moderationMode'] : $defaults['moderationMode'];
		if (!in_array($moderationMode, self::MODERATION_MODES, true)) {
			$moderationMode = self::MODERATION_MODERATE_ALL;
		}
		if ($moderationModeProvided) {
			$requirePriorApproval = self::MODERATION_REQUIRE_PRIOR_APPROVAL === $moderationMode;
		} else {
			$requirePriorApproval = (bool) ($raw['requirePriorApproval'] ?? false);
			if ($requirePriorApproval) {
				$moderationMode = self::MODERATION_REQUIRE_PRIOR_APPROVAL;
			}
		}

		$honeypotField = is_string($raw['honeypotField'] ?? null) && '' !== trim($raw['honeypotField']) ?
			preg_replace('/[^a-zA-Z0-9_]/', '', trim($raw['honeypotField'])) ?: '_hp_website' :
			'_hp_website';

		$blockedKeywords = [];
		if (is_array($raw['blockedKeywords'] ?? null)) {
			foreach ($raw['blockedKeywords'] as $kw) {
				if (is_string($kw) && '' !== trim($kw)) {
					$blockedKeywords[] = trim($kw);
				}
			}
		}

		return [
			'allowedObjectTypes' => $allowedTypes,
			'requireLogin' => (bool) ($raw['requireLogin'] ?? $defaults['requireLogin']),
			'autoCloseAfterDays' => $autoCloseDays,
			'moderationMode' => $moderationMode,
			'requirePriorApproval' => $requirePriorApproval,
			'threadingEnabled' => (bool) ($raw['threadingEnabled'] ?? $defaults['threadingEnabled']),
			'maxThreadDepth' => max(0, min(6, (int) ($raw['maxThreadDepth'] ?? $defaults['maxThreadDepth']))),
			'allowAuthorUrl' => (bool) ($raw['allowAuthorUrl'] ?? $defaults['allowAuthorUrl']),
			'maxBodyLength' => max(100, min(20000, (int) ($raw['maxBodyLength'] ?? $defaults['maxBodyLength']))),
			'allowUserDelete' => (bool) ($raw['allowUserDelete'] ?? $defaults['allowUserDelete']),
			'allowUserEdit' => (bool) ($raw['allowUserEdit'] ?? $defaults['allowUserEdit']),
			'userEditWindowMinutes' => max(1, min(1440, (int) ($raw['userEditWindowMinutes'] ?? $defaults['userEditWindowMinutes']))),
			'remoderateOnEdit' => (bool) ($raw['remoderateOnEdit'] ?? $defaults['remoderateOnEdit']),
			'honeypotEnabled' => (bool) ($raw['honeypotEnabled'] ?? $defaults['honeypotEnabled']),
			'honeypotField' => $honeypotField,
			'timeTrapEnabled' => (bool) ($raw['timeTrapEnabled'] ?? $defaults['timeTrapEnabled']),
			'minSubmitSeconds' => max(0, min(60, (int) ($raw['minSubmitSeconds'] ?? $defaults['minSubmitSeconds']))),
			'duplicateCheckEnabled' => (bool) ($raw['duplicateCheckEnabled'] ?? $defaults['duplicateCheckEnabled']),
			'duplicateWindowSeconds' => max(10, min(86400, (int) ($raw['duplicateWindowSeconds'] ?? $defaults['duplicateWindowSeconds']))),
			'contentHeuristicsEnabled' => (bool) ($raw['contentHeuristicsEnabled'] ?? $defaults['contentHeuristicsEnabled']),
			'maxLinks' => max(0, min(50, (int) ($raw['maxLinks'] ?? $defaults['maxLinks']))),
			'blockedKeywords' => array_values(array_unique($blockedKeywords)),
			'captchaEnabled' => (bool) ($raw['captchaEnabled'] ?? $defaults['captchaEnabled']),
			'rateLimitEnabled' => (bool) ($raw['rateLimitEnabled'] ?? $defaults['rateLimitEnabled']),
			'firewallStrikesEnabled' => (bool) ($raw['firewallStrikesEnabled'] ?? $defaults['firewallStrikesEnabled']),
			'spamThreshold' => max(1, min(200, (int) ($raw['spamThreshold'] ?? $defaults['spamThreshold']))),
		];
	}

	/**
	 * Converts CommentSettings into the spamConfig array consumed by iikiti-forms.
	 *
	 * @param array<string, mixed> $settings
	 *
	 * @return array<string, mixed>
	 */
	public function toFormSpamConfig(array $settings): array
	{
		return [
			'honeypotEnabled' => (bool) ($settings['honeypotEnabled'] ?? true),
			'honeypotField' => (string) ($settings['honeypotField'] ?? '_hp_website'),
			'timeTrapEnabled' => (bool) ($settings['timeTrapEnabled'] ?? true),
			'minSubmitSeconds' => (int) ($settings['minSubmitSeconds'] ?? 2),
			'duplicateCheckEnabled' => (bool) ($settings['duplicateCheckEnabled'] ?? true),
			'duplicateWindowSeconds' => (int) ($settings['duplicateWindowSeconds'] ?? 600),
			'contentHeuristicsEnabled' => (bool) ($settings['contentHeuristicsEnabled'] ?? true),
			'linkCheckEnabled' => (bool) ($settings['contentHeuristicsEnabled'] ?? true),
			'keywordCheckEnabled' => (bool) ($settings['contentHeuristicsEnabled'] ?? true),
			'maxLinks' => (int) ($settings['maxLinks'] ?? 3),
			'blockedKeywords' => is_array($settings['blockedKeywords'] ?? null) ? $settings['blockedKeywords'] : [],
			'bypassCaptcha' => !(bool) ($settings['captchaEnabled'] ?? true),
			'rateLimitEnabled' => (bool) ($settings['rateLimitEnabled'] ?? true),
			'firewallStrikesEnabled' => (bool) ($settings['firewallStrikesEnabled'] ?? true),
			'spamThreshold' => (int) ($settings['spamThreshold'] ?? 50),
		];
	}
}
