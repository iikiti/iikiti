<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Presenter;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\Extension\RelatedContent\Contract\RelatedItemPresenterInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedItemView;
use iikiti\Extension\RelatedContent\Service\PropertyTextHelper;

final readonly class CustomContentEntryPresenter implements RelatedItemPresenterInterface
{
	#[\Override]
	public function supports(string $objectType): bool
	{
		return 'customcontententry' === strtolower(trim($objectType));
	}

	#[\Override]
	public function isEligible(DbObject $object): bool
	{
		return $object instanceof CustomContentEntry;
	}

	#[\Override]
	public function presentMany(array $objects): array
	{
		$views = [];
		foreach ($objects as $object) {
			if (!$object instanceof CustomContentEntry) {
				continue;
			}
			$id = (int) ($object->getId() ?? 0);
			if ($id <= 0) {
				continue;
			}
			$title = trim($object->getTitle());
			if ('' === $title) {
				$title = PropertyTextHelper::readString($object, 'title') ?? sprintf('Entry #%d', $id);
			}
			$excerpt = PropertyTextHelper::readString($object, 'summary') ??
				PropertyTextHelper::readString($object, 'description') ??
				'';
			$path = trim($object->getPath() ?? '');
			$url = '' === $path ? '#' : '/'.ltrim($path, '/');
			$imageId = PropertyTextHelper::readPositiveInt($object, 'featured_image_id');

			$views[$id] = new RelatedItemView(
				id: $id,
				type: 'customcontententry',
				title: mb_substr($title, 0, 200),
				url: $url,
				imageAssetId: $imageId,
				excerpt: mb_substr(trim(strip_tags($excerpt)), 0, 300),
			);
		}

		return $views;
	}
}
