<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Template;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.forms.email_template_provider')]
interface FormEmailTemplateProviderInterface
{
	/** @return list<FormEmailTemplateDescriptor> */
	public function getEmailTemplates(): array;
}
