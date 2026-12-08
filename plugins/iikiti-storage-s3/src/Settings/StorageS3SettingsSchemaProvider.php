<?php

declare(strict_types=1);

namespace iikiti\Extension\StorageS3\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;

final readonly class StorageS3SettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-storage-s3',
				label: 'S3 Object Storage',
				scopes: [SettingsScope::Application],
				fields: [
					new SettingsField(key: 'enabled', type: 'bool', label: 'Enable S3 Storage', default: false, order: 10),
					new SettingsField(key: 'bucket', type: 'string', label: 'Bucket Name', default: '', order: 20),
					new SettingsField(key: 'region', type: 'string', label: 'AWS Region', default: 'us-east-1', order: 30),
					new SettingsField(key: 'endpoint', type: 'url', label: 'Custom Endpoint URL', default: '', order: 40),
					new SettingsField(key: 'accessKey', type: 'string', label: 'Access Key ID', default: '', order: 50),
					new SettingsField(key: 'secretKey', type: 'secret', label: 'Secret Access Key', sensitive: true, order: 60),
					new SettingsField(key: 'prefix', type: 'string', label: 'Object Key Prefix', default: '', order: 70),
				],
				pluginSlug: 'iikiti-storage-s3',
				description: 'S3-compatible object storage credentials and bucket configuration.',
				requiredRoles: ['ROLE_ADMIN', 'ROLE_SYSTEM'],
			),
		];
	}
}
