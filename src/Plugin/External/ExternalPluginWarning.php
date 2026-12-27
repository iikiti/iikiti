<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External;

/**
 * Canonical security warning displayed before installing or updating any
 * custom-built or third-party plugin obtained outside the iikiti store.
 */
final class ExternalPluginWarning
{
	public const WARNING_VERSION = '2026-12-v1';

	public const TITLE = 'Unmonitored External Plugin';

	public const MESSAGE = 'External and custom plugins are not reviewed or monitored by iikiti for safety, security, or compatibility. Plugins execute inside the CMS PHP process with full application privileges. Only install or update this plugin if you trust the publisher and will actively monitor the repository yourself.';

	/**
	 * @return array{version: string, title: string, message: string, requiresAcknowledgement: true}
	 */
	public static function toArray(): array
	{
		return [
			'version' => self::WARNING_VERSION,
			'title' => self::TITLE,
			'message' => self::MESSAGE,
			'requiresAcknowledgement' => true,
		];
	}
}
