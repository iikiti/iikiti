<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Pipeline;

use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\Directory\DirectoryBundle;
use iikiti\Extension\Directory\Service\DirectoryIndexSynchronizer;
use iikiti\Extension\Directory\Service\DirectoryOwnerEditTokenManager;

final readonly class DirectoryPipelineProvider implements PipelineTriggerProviderInterface, PipelineActionProviderInterface, PipelineContextLinkProviderInterface
{
	public function __construct(
		private DirectoryOwnerEditTokenManager $tokenManager,
		private DirectoryIndexSynchronizer $indexSynchronizer,
		private CustomContentEntryRepository $entries,
		private PluginActivationChecker $activationChecker,
		private SiteRepository $sites,
	) {
	}

	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: 'directory.submission_created',
				label: 'Directory Submission Created',
				pluginSlug: DirectoryBundle::PLUGIN_SLUG,
				group: 'Directory',
				description: 'Fired post-commit when a content-intake form creates a draft directory entry. Never emits raw owner-edit tokens.',
			),
			new PipelineTriggerDescriptor(
				key: 'directory.entry_owner_updated',
				label: 'Directory Entry Owner Updated',
				pluginSlug: DirectoryBundle::PLUGIN_SLUG,
				group: 'Directory',
				description: 'Fired when an entry owner submits edits (staged for moderation or applied live).',
			),
			new PipelineTriggerDescriptor(
				key: 'directory.entry_published',
				label: 'Directory Entry Published',
				pluginSlug: DirectoryBundle::PLUGIN_SLUG,
				group: 'Directory',
				description: 'Fired when a directory entry transitions to published.',
			),
		];
	}

	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'directory.revoke_owner_edit_tokens',
				label: 'Revoke Owner-Edit Tokens',
				pluginSlug: DirectoryBundle::PLUGIN_SLUG,
				group: 'Directory',
				description: 'Revokes all active owner-edit tokens for a given directory entry ID.',
			),
			new PipelineActionDescriptor(
				key: 'directory.reindex_entry',
				label: 'Reindex Directory Entry',
				pluginSlug: DirectoryBundle::PLUGIN_SLUG,
				group: 'Directory',
				description: 'Refreshes the denormalized directory_entry_index row for a given entry ID.',
			),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			'directory.revoke_owner_edit_tokens' => new readonly class($this->tokenManager, $this->activationChecker, $this->sites) implements PipelineActionHandlerInterface {
				public function __construct(
					private DirectoryOwnerEditTokenManager $tokenManager,
					private PluginActivationChecker $activationChecker,
					private SiteRepository $sites,
				) {
				}

				public function execute(PipelineNodeContext $context): PipelineNodeResult
				{
					$entryId = (int) ($context->inputs['entryId'] ?? 0);
					$siteId = $context->siteId;
					if ($entryId <= 0 || $siteId <= 0) {
						return PipelineNodeResult::throwError('INVALID_INPUT', 'entryId and siteId are required.');
					}
					$site = $this->sites->find($siteId);
					if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(DirectoryBundle::PLUGIN_SLUG, $site)) {
						return PipelineNodeResult::throwError('PLUGIN_INACTIVE', 'iikiti-directory is not active for this site.');
					}
					$revoked = $this->tokenManager->revokeAllForEntry($siteId, $entryId, actorType: 'system');

					return PipelineNodeResult::continue(['revokedCount' => $revoked]);
				}
			},
			'directory.reindex_entry' => new readonly class($this->entries, $this->indexSynchronizer, $this->activationChecker, $this->sites) implements PipelineActionHandlerInterface {
				public function __construct(
					private CustomContentEntryRepository $entries,
					private DirectoryIndexSynchronizer $indexSynchronizer,
					private PluginActivationChecker $activationChecker,
					private SiteRepository $sites,
				) {
				}

				public function execute(PipelineNodeContext $context): PipelineNodeResult
				{
					$entryId = (int) ($context->inputs['entryId'] ?? 0);
					$siteId = $context->siteId;
					$site = $siteId > 0 ? $this->sites->find($siteId) : null;
					if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(DirectoryBundle::PLUGIN_SLUG, $site)) {
						return PipelineNodeResult::throwError('PLUGIN_INACTIVE', 'iikiti-directory is not active for this site.');
					}
					$entry = $entryId > 0 ? $this->entries->find($entryId) : null;
					if (!$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId) {
						return PipelineNodeResult::throwError('NOT_FOUND', 'Directory entry not found for site.');
					}
					$this->indexSynchronizer->syncEntry($entry);

					return PipelineNodeResult::continue(['entryId' => $entryId]);
				}
			},
			default => null,
		};
	}

	public function supports(string $contextType): bool
	{
		return 'directory' === $contextType || 'directory_profile' === $contextType;
	}

	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		if (!$this->supports($contextType)) {
			return null;
		}

		return [
			'label' => 'Open Directory Builder',
			'path' => '/directory',
		];
	}
}
