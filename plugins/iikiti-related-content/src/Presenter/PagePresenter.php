<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Presenter;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\Extension\RelatedContent\Contract\RelatedItemPresenterInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedItemView;
use iikiti\Extension\RelatedContent\Service\PropertyTextHelper;

final readonly class PagePresenter implements RelatedItemPresenterInterface
{
	#[\Override]
	public function supports(string $objectType): bool
	{
		return 'page' === strtolower(trim($objectType));
	}

	#[\Override]
	public function isEligible(DbObject $object): bool
	{
		return $object instanceof Page;
	}

	#[\Override]
	public function presentMany(array $objects): array
	{
		$views = [];
		foreach ($objects as $object) {
			if (!$object instanceof Page) {
				continue;
			}
			$id = (int) ($object->getId() ?? 0);
			if ($id <= 0) {
				continue;
			}
			$title = trim($object->getTitle());
			if ('' === $title) {
				$title = PropertyTextHelper::readString($object, 'title') ??
					PropertyTextHelper::readString($object, 'page_title') ??
					sprintf('Page #%d', $id);
			}
			$excerpt = PropertyTextHelper::readString($object, 'meta_description') ??
				PropertyTextHelper::readString($object, 'description') ??
				'';
			$path = trim($object->getPagePath() ?? '');
			$url = '' === $path || '/' === $path ? '/' : '/'.ltrim($path, '/');
			$imageId = PropertyTextHelper::readPositiveInt($object, 'featured_image_id') ??
				PropertyTextHelper::readPositiveInt($object, 'og_image_id');

			$views[$id] = new RelatedItemView(
				id: $id,
				type: 'page',
				title: mb_substr($title, 0, 200),
				url: $url,
				imageAssetId: $imageId,
				excerpt: mb_substr(trim(strip_tags($excerpt)), 0, 300),
			);
		}

		return $views;
	}
}
