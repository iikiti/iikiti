<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\CMS\Web\Fragment\FragmentContext;
use iikiti\CMS\Web\Fragment\FragmentRuntime;
use Symfony\Component\HttpFoundation\Request;

/**
 * Contributes the deterministic, edge-cache-safe <head> Consent Mode v2 +
 * IAB GPP/TCF/USP stub and the consent banner fragment to rendered public pages.
 */
final class ConsentPageRenderContributor implements PageRenderContributorInterface
{
	/**
	 * 100% deterministic inline <head> stub (zero per-request tokens/nonces in body)
	 * so EdgeCacheResponseSubscriber + CspHashModeProcessor hash it cleanly.
	 */
	private const DETERMINISTIC_HEAD_STUB = '<script>(function(){window.dataLayer=window.dataLayer||[];window.gtag=window.gtag||function(){window.dataLayer.push(arguments);};window.gtag("consent","default",{ad_storage:"denied",analytics_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",functionality_storage:"denied",personalization_storage:"denied",security_storage:"granted",wait_for_update:500});if(typeof window.__gpp!=="function"){var q=[];window.__gpp=function(c,cb,p){q.push([c,cb,p]);};window.__gpp.queue=q;}if(typeof window.__tcfapi!=="function"){var tq=[];window.__tcfapi=function(c,v,cb,p){tq.push([c,v,cb,p]);};window.__tcfapi.queue=tq;}if(typeof window.__uspapi!=="function"){var uq=[];window.__uspapi=function(c,v,cb){uq.push([c,v,cb]);};window.__uspapi.queue=uq;}})();</script>';

	public function __construct(
		private readonly ?FragmentRuntime $fragmentRuntime = null,
	) {
	}

	public function contribute(
		Request $request,
		?Site $site,
		?DbObject $object,
		Template $template,
		bool $editorMode,
		array $state,
	): ?PageRenderContribution {
		if (
			$editorMode ||
			!$site instanceof Site ||
			null === $this->fragmentRuntime ||
			!$this->fragmentRuntime->isAvailable('consent-management.banner', $site)
		) {
			return null;
		}

		$html = $this->fragmentRuntime->render(
			'consent-management.banner',
			new FragmentContext($site, $request->getLocale()),
		)->html;

		if ('' === $html) {
			return null;
		}

		return new PageRenderContribution(
			headHtml: [self::DETERMINISTIC_HEAD_STUB],
			bodyBefore: [$html],
			templateVars: ['iikiti_consent_enabled' => true],
		);
	}
}
