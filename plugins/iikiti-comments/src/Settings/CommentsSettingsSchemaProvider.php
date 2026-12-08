<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsSection;
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Service\CommentSettings;

final readonly class CommentsSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.'.CommentsBundle::PLUGIN_SLUG,
				label: 'Comments',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'allowedObjectTypes', type: 'list', label: 'Allowed Object Types', default: [], section: 'moderation', order: 10),
					new SettingsField(key: 'requireLogin', type: 'bool', label: 'Require Login', default: false, section: 'moderation', order: 20),
					new SettingsField(key: 'moderationMode', type: 'select', label: 'Moderation Mode', default: CommentSettings::MODERATION_MODERATE_ALL, options: [
						['value' => CommentSettings::MODERATION_MODERATE_ALL, 'label' => 'Moderate All'],
						['value' => CommentSettings::MODERATION_REQUIRE_PRIOR_APPROVAL, 'label' => 'Require Prior Approval'],
						['value' => CommentSettings::MODERATION_AUTO_APPROVE, 'label' => 'Auto-Approve'],
					], section: 'moderation', order: 30),
					new SettingsField(key: 'threadingEnabled', type: 'bool', label: 'Enable Threading', default: true, section: 'moderation', order: 40),
					new SettingsField(key: 'maxThreadDepth', type: 'int', label: 'Max Thread Depth', default: 3, min: 1, max: 10, section: 'moderation', order: 50),
					new SettingsField(key: 'maxBodyLength', type: 'int', label: 'Max Comment Length', default: 5000, min: 50, max: 50000, section: 'moderation', order: 60),
					new SettingsField(key: 'honeypotEnabled', type: 'bool', label: 'Enable Honeypot', default: true, section: 'spam', order: 10),
					new SettingsField(key: 'timeTrapEnabled', type: 'bool', label: 'Enable Time Trap', default: true, section: 'spam', order: 20),
					new SettingsField(key: 'spamThreshold', type: 'int', label: 'Spam Score Threshold', default: 50, min: 1, max: 500, section: 'spam', order: 30),
					new SettingsField(key: 'maxLinks', type: 'int', label: 'Max Allowed Links', default: 3, min: 0, max: 50, section: 'spam', order: 40),
					new SettingsField(key: 'blockedKeywords', type: 'list', label: 'Blocked Keywords', default: [], section: 'spam', order: 50),
				],
				pluginSlug: CommentsBundle::PLUGIN_SLUG,
				description: 'Comment moderation, threading, and spam protection settings.',
				sections: [
					new SettingsSection('moderation', 'Moderation & Threading', null, 10),
					new SettingsSection('spam', 'Spam Protection', null, 20),
				],
			),
		];
	}
}
