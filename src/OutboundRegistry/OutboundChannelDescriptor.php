<?php

declare(strict_types=1);

namespace iikiti\CMS\OutboundRegistry;

final readonly class OutboundChannelDescriptor
{
	public const TYPE_EMAIL_NOTIFICATION = 'email_notification';
	public const TYPE_WEBHOOK = 'webhook';
	public const TYPE_INTEGRATION = 'integration';

	/**
	 * @param list<OutboundChannelAssignmentDescriptor> $assignments
	 */
	public function __construct(
		public int $siteId,
		public string $channelType,
		public string $pluginSlug,
		public string $externalKey,
		public string $name,
		public string $scope = 'local',
		public bool $enabled = true,
		public string $providerKey = 'smtp',
		public string $targetSummary = '',
		public ?string $adminUrl = null,
		public ?string $lastStatus = null,
		public array $assignments = [],
	) {
	}
}
