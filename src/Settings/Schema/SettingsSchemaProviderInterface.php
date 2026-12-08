<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Schema;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by core and plugins to declare standardized settings schemas.
 * Schemas automatically receive concurrency protection, revisions/rollback,
 * secret masking, audit logging, and an auto-generated Admin Settings UI.
 */
#[AutoconfigureTag('iikiti.cms.settings_schema')]
interface SettingsSchemaProviderInterface
{
	/** @return iterable<SettingsSchema> */
	public function getSettingsSchemas(): iterable;
}
