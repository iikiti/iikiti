<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Lexeme;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;

final class CoreContentPublishingTypeProvider implements ContentPublishingTypeProviderInterface
{
	#[\Override]
	public function getPublishingTypes(): iterable
	{
		yield new ContentPublishingTypeDefinition(
			objectType: 'page',
			entityClass: Page::class,
			label: 'Page',
			permissionObjectType: 'Page',
			supportsUnpublish: true,
			publishOnCreate: false,
			supportsPreview: true,
		);
		yield new ContentPublishingTypeDefinition(
			objectType: 'template',
			entityClass: Template::class,
			label: 'Template',
			permissionObjectType: 'Template',
			supportsUnpublish: false,
			publishOnCreate: true,
			supportsPreview: true,
		);
		yield new ContentPublishingTypeDefinition(
			objectType: 'shell',
			entityClass: Shell::class,
			label: 'Shell',
			permissionObjectType: 'Template',
			supportsUnpublish: true,
			publishOnCreate: false,
			supportsPreview: false,
		);
		yield new ContentPublishingTypeDefinition(
			objectType: 'lexeme',
			entityClass: Lexeme::class,
			label: 'Lexeme',
			permissionObjectType: 'Lexeme',
			supportsUnpublish: true,
			publishOnCreate: false,
			supportsPreview: false,
		);
		yield new ContentPublishingTypeDefinition(
			objectType: 'customcontententry',
			entityClass: CustomContentEntry::class,
			label: 'Custom Content Entry',
			permissionObjectType: 'CustomContentEntry',
			supportsUnpublish: true,
			publishOnCreate: false,
			supportsPreview: true,
		);
		yield new ContentPublishingTypeDefinition(
			objectType: 'site_home',
			entityClass: Site::class,
			label: 'Site Home',
			permissionObjectType: 'Site',
			supportsUnpublish: false,
			publishOnCreate: true,
			supportsPreview: true,
		);
		yield new ContentPublishingTypeDefinition(
			objectType: 'digital_asset',
			entityClass: AbstractDigitalAsset::class,
			label: 'Digital Asset',
			permissionObjectType: 'DigitalAsset',
			supportsUnpublish: true,
			publishOnCreate: false,
			supportsPreview: false,
			defaultWorkflowKey: ContentPublishingGraphFactory::DIRECT_WORKFLOW_KEY,
		);
	}
}
