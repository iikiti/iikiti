<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Twig;

use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;
use iikiti\Extension\BusinessLocations\Repository\BusinessRepository;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class BusinessLocationsTwigExtension extends AbstractExtension
{
	public function __construct(
		private readonly BusinessRepository $businesses,
		private readonly BusinessLocationRepository $locations,
		private readonly DynamicVariableResolver $variables,
	) {
	}

	public function getFunctions(): array
	{
		return [
			new TwigFunction('iikiti_business_field', [$this, 'renderField'], ['is_safe' => ['html']]),
			new TwigFunction('iikiti_business_location', [$this, 'resolveLocation']),
			new TwigFunction('iikiti_business_locations', [$this, 'resolveLocations']),
		];
	}

	public function renderField(string $targetKind, string $slug, string $field, string $format = 'plain'): string
	{
		$ns = 'location' === $targetKind ? 'location' : 'business';
		$cleanSlug = '' !== trim($slug) ? strtolower(trim($slug)) : 'primary';
		$cleanField = strtolower(trim($field));
		$cleanFmt = strtolower(trim($format));

		if (
			1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $cleanSlug) ||
			1 !== preg_match('/^[a-z][a-z0-9_.-]{0,63}$/', $cleanField) ||
			('' !== $cleanFmt && 1 !== preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $cleanFmt))
		) {
			return '';
		}

		$token = '' !== $cleanFmt && 'plain' !== $cleanFmt ?
			'{{'.$ns.'.'.$cleanSlug.'.'.$cleanField.'|'.$cleanFmt.'}}' :
			'{{'.$ns.'.'.$cleanSlug.'.'.$cleanField.'}}';

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;

		return $this->variables->resolveText($token, $site, allowHtml: true, editorMode: false);
	}

	/** @return array<string, mixed>|null */
	public function resolveLocation(string $slug = 'primary'): ?array
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		if ($siteId < 1) {
			return null;
		}
		$clean = strtolower(trim($slug));
		$loc = '' === $clean || 'primary' === $clean ?
			$this->locations->findPrimaryForSite($siteId) :
			$this->locations->findBySlugForSite($siteId, $clean);

		return $loc?->toArray();
	}

	/** @return list<array<string, mixed>> */
	public function resolveLocations(string $businessSlug = ''): array
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		if ($siteId < 1) {
			return [];
		}
		$all = $this->locations->findForSite($siteId);
		$cleanBiz = strtolower(trim($businessSlug));
		if ('' !== $cleanBiz) {
			$biz = $this->businesses->findBySlugForSite($siteId, $cleanBiz);
			$bizId = $biz?->getId();
			$all = array_values(array_filter(
				$all,
				static fn (BusinessLocation $l): bool => null !== $bizId && $l->getBusinessId() === $bizId,
			));
		}

		return array_map(static fn (BusinessLocation $l): array => $l->toArray(), $all);
	}
}
