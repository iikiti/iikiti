<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Manifest;

use iikiti\CMS\DigitalAsset\Publish\DigitalAssetDeliveryGuardInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Security\SectionAccessEvaluator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Pure Web App Manifest builder. Batch-loads icon assets and skips any asset
 * that is missing, effectively private, in a restricted folder, wrong-site,
 * or blocked by a delivery guard rather than emitting 404 URLs.
 */
final readonly class WebManifestBuilder
{
	/**
	 * @param iterable<DigitalAssetDeliveryGuardInterface> $deliveryGuards
	 */
	public function __construct(
		private ?ObjectRepository $objectRepository = null,
		private ?SectionAccessEvaluator $sectionAccessEvaluator = null,
		#[AutowireIterator('iikiti.digital_asset_delivery_guard')]
		private iterable $deliveryGuards = [],
	) {
	}

	/**
	 * @param array<string, mixed> $values
	 *
	 * @return array<string, mixed>
	 */
	public function build(Site $site, array $values): array
	{
		$siteId = (int) ($site->getId() ?? 0);
		$name = trim((string) ($values['name'] ?? ''));
		if ('' === $name) {
			$name = $this->readSiteString($site, 'title') ?? $this->readSiteString($site, 'name') ?? 'Site';
		}
		$shortName = trim((string) ($values['shortName'] ?? ''));
		if ('' === $shortName) {
			$shortName = mb_substr($name, 0, 12);
		}
		$startUrl = $this->normalizeStartUrl((string) ($values['startUrl'] ?? '/'));

		$manifest = [
			'id' => $startUrl,
			'name' => $name,
			'short_name' => $shortName,
			'description' => trim((string) ($values['description'] ?? '')),
			'start_url' => $startUrl,
			'scope' => '/',
			'display' => (string) ($values['display'] ?? 'standalone'),
			'orientation' => (string) ($values['orientation'] ?? 'any'),
			'theme_color' => self::normalizeHexColor((string) ($values['themeColor'] ?? ''), '#1e293b'),
			'background_color' => self::normalizeHexColor((string) ($values['backgroundColor'] ?? ''), '#ffffff'),
			'lang' => $this->readSiteString($site, 'locale') ?? 'en',
			'dir' => 'auto',
			'icons' => $this->resolveIcons($site, $siteId, $values),
		];

		if ('' === $manifest['description']) {
			unset($manifest['description']);
		}

		return $manifest;
	}

	public static function normalizeHexColor(string $color, string $default): string
	{
		return 1 === preg_match('/^#[0-9a-fA-F]{6}$/D', $color) ? $color : $default;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public function resolvePublicAssetUrl(Site $site, array $values, string $settingKey): ?string
	{
		$siteId = (int) ($site->getId() ?? 0);
		$assetId = trim((string) ($values[$settingKey] ?? ''));
		if ('' === $assetId || !ctype_digit($assetId)) {
			return null;
		}
		$assets = $this->batchLoadDeliverableAssets($site, $siteId, [(int) $assetId]);
		$asset = $assets[(int) $assetId] ?? null;
		if (null === $asset) {
			return null;
		}

		return '/assets/'.$asset->getPublicToken().'/original';
	}

	/**
	 * @param array<string, mixed> $values
	 *
	 * @return list<array{src: string, sizes: string, type: string, purpose: string}>
	 */
	private function resolveIcons(Site $site, int $siteId, array $values): array
	{
		$specs = [
			['key' => 'icon192AssetId', 'sizes' => '192x192', 'purpose' => 'any'],
			['key' => 'icon512AssetId', 'sizes' => '512x512', 'purpose' => 'any'],
			['key' => 'iconMaskableAssetId', 'sizes' => '512x512', 'purpose' => 'maskable'],
		];

		$ids = [];
		foreach ($specs as $spec) {
			$raw = trim((string) ($values[$spec['key']] ?? ''));
			if ('' !== $raw && ctype_digit($raw)) {
				$ids[] = (int) $raw;
			}
		}
		$assets = $this->batchLoadDeliverableAssets($site, $siteId, $ids);

		$icons = [];
		foreach ($specs as $spec) {
			$raw = trim((string) ($values[$spec['key']] ?? ''));
			if ('' === $raw || !ctype_digit($raw)) {
				continue;
			}
			$asset = $assets[(int) $raw] ?? null;
			if (null === $asset) {
				continue;
			}
			$width = $asset->getWidth();
			$height = $asset->getHeight();
			$sizes = (null !== $width && null !== $height && $width > 0 && $height > 0) ?
				$width.'x'.$height :
				$spec['sizes'];
			$icons[] = [
				'src' => '/assets/'.$asset->getPublicToken().'/original',
				'sizes' => $sizes,
				'type' => strtolower($asset->getMimeType()),
				'purpose' => $spec['purpose'],
			];
		}

		return $icons;
	}

	/**
	 * @param list<int> $ids
	 *
	 * @return array<int, AbstractDigitalAsset>
	 */
	private function batchLoadDeliverableAssets(Site $site, int $siteId, array $ids): array
	{
		if ([] === $ids || null === $this->objectRepository) {
			return [];
		}

		$found = $this->objectRepository->findBy(['id' => array_values(array_unique($ids))]);
		$result = [];
		foreach ($found as $object) {
			if (!$object instanceof AbstractDigitalAsset) {
				continue;
			}
			if ($siteId > 0 && (int) $object->getSiteId() !== $siteId) {
				continue;
			}
			if ($object->isEffectivelyPrivate()) {
				continue;
			}
			if (null !== $this->sectionAccessEvaluator && !$this->sectionAccessEvaluator->isPubliclyAccessible($object, $site)) {
				continue;
			}
			$blocked = false;
			foreach ($this->deliveryGuards as $guard) {
				try {
					$guard->assertCanDeliver($object, $object->getChecksum());
				} catch (AccessDeniedHttpException) {
					$blocked = true;
					break;
				}
			}
			if ($blocked) {
				continue;
			}
			$result[(int) $object->getId()] = $object;
		}

		return $result;
	}

	private function normalizeStartUrl(string $raw): string
	{
		$startUrl = trim($raw);
		if (
			'' === $startUrl ||
			!str_starts_with($startUrl, '/') ||
			str_starts_with($startUrl, '//') ||
			str_contains($startUrl, '\\') ||
			str_contains($startUrl, '..')
		) {
			return '/';
		}

		return $startUrl;
	}

	private function readSiteString(Site $site, string $property): ?string
	{
		$value = $site->getProperties()->get($property)?->getValue();

		return is_string($value) && '' !== trim($value) ? trim($value) : null;
	}
}
