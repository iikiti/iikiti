<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Allows plugins to contribute `<head>` HTML (such as dynamically discovered
 * font `@font-face` stylesheets and preloads) after page content has been
 * composed into the document.
 *
 * On monolithic/preview HTML renders (`render()`, `renderPreview()`), `$renderedHtml`
 * contains the composed HTML so contributors can inspect final rendered text.
 * On Consumer-mode manifest renders (`renderManifest()`, `renderPreviewManifest()`),
 * `$renderedHtml` is `null` and contributors must derive output from `$state`.
 */
#[AutoconfigureTag('iikiti.cms.page_post_render_contributor')]
interface PagePostRenderContributorInterface
{
	/**
	 * @param array<string,mixed>      $state        Prepared page-rendering state
	 * @param (\Closure():string)|null $htmlProvider Lazy provider for composed HTML (null on manifest renders)
	 */
	public function contributeAfterRender(
		Request $request,
		?Site $site,
		?DbObject $object,
		Template $template,
		bool $editorMode,
		array $state,
		?\Closure $htmlProvider,
	): ?string;
}
