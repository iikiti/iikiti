<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Preview;

use iikiti\CMS\Entity\Content\ContentPreviewLink;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional renderer for plugin-defined publishable DbObject subtypes that
 * do not render through the standard Page/Template block pipeline.
 */
#[AutoconfigureTag('iikiti.cms.preview_target_renderer')]
interface PreviewTargetRendererInterface
{
	public function supports(string $objectType): bool;

	public function render(Request $request, ContentPreviewLink $link, DbObject $target, Site $site): Response;
}
