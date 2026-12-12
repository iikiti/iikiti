<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Twig;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\ContentOptimization\Service\BreadcrumbTrailResolver;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ContentOptimizationTwigExtension extends AbstractExtension
{
	public function __construct(
		private readonly BreadcrumbTrailResolver $breadcrumbs,
		private readonly RequestStack $requestStack,
	) {
	}

	public function getFunctions(): array
	{
		return [
			new TwigFunction('iikiti_breadcrumbs', [$this, 'resolveBreadcrumbs']),
		];
	}

	/**
	 * @return list<array{label:string,url:string,isCurrent:bool}>
	 */
	public function resolveBreadcrumbs(?DbObject $object = null, string $homeLabel = ''): array
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$request = $this->requestStack->getCurrentRequest();
		$siteRoot = null !== $request ? $request->getSchemeAndHttpHost().'/' : '/';
		$canonicalUrl = null !== $request ? $request->getSchemeAndHttpHost().$request->getPathInfo() : $siteRoot;
		$rawSiteTitle = $site instanceof Site ? $site->getProperties()->get('title')?->getValue() : null;
		$siteName = is_string($rawSiteTitle) && '' !== trim($rawSiteTitle) ? trim($rawSiteTitle) : 'Home';
		$pageTitle = null !== $object && method_exists($object, 'getTitle') ? trim((string) $object->getTitle()) : '';

		return $this->breadcrumbs->resolve(
			$site,
			$object,
			$siteRoot,
			$siteName,
			$pageTitle,
			$canonicalUrl,
			'' !== trim($homeLabel) ? ['homeLabel' => trim($homeLabel)] : [],
		);
	}
}
