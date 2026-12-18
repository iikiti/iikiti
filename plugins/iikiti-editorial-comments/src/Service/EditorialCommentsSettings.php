<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;

final readonly class EditorialCommentsSettings
{
	public const string PLUGIN_SLUG = EditorialCommentsBundle::PLUGIN_SLUG;
	public const array VALID_POLICIES = ['off', 'warn', 'block'];

	/**
	 * @return array{
	 *     unresolved_publish_policy: string,
	 *     notify_mentions_email: bool,
	 *     sync_review_tasks: bool,
	 *     auto_resolve_on_publish: bool,
	 * }
	 */
	public function forSite(?Site $site): array
	{
		$raw = [];
		if ($site instanceof Site) {
			$raw = (array) $site->getConfiguration()->getPluginConfiguration(self::PLUGIN_SLUG);
		}

		$policy = is_string($raw['unresolvedPublishPolicy'] ?? null) ? strtolower(trim($raw['unresolvedPublishPolicy'])) : 'warn';
		if (!in_array($policy, self::VALID_POLICIES, true)) {
			$policy = 'warn';
		}

		return [
			'unresolved_publish_policy' => $policy,
			'notify_mentions_email' => (bool) ($raw['notifyMentionsEmail'] ?? true),
			'sync_review_tasks' => (bool) ($raw['syncReviewTasks'] ?? true),
			'auto_resolve_on_publish' => (bool) ($raw['autoResolveOnPublish'] ?? false),
		];
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array{
	 *     unresolvedPublishPolicy: string,
	 *     notifyMentionsEmail: bool,
	 *     syncReviewTasks: bool,
	 *     autoResolveOnPublish: bool,
	 * }
	 */
	public function normalizeForSave(array $input, Site $site): array
	{
		$current = $this->forSite($site);
		$policy = is_string($input['unresolvedPublishPolicy'] ?? null) ?
			strtolower(trim($input['unresolvedPublishPolicy'])) :
			$current['unresolved_publish_policy'];
		if (!in_array($policy, self::VALID_POLICIES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid unresolvedPublishPolicy "%s". Allowed: off, warn, block.', $policy));
		}

		return [
			'unresolvedPublishPolicy' => $policy,
			'notifyMentionsEmail' => array_key_exists('notifyMentionsEmail', $input) ? (bool) $input['notifyMentionsEmail'] : $current['notify_mentions_email'],
			'syncReviewTasks' => array_key_exists('syncReviewTasks', $input) ? (bool) $input['syncReviewTasks'] : $current['sync_review_tasks'],
			'autoResolveOnPublish' => array_key_exists('autoResolveOnPublish', $input) ? (bool) $input['autoResolveOnPublish'] : $current['auto_resolve_on_publish'],
		];
	}
}
