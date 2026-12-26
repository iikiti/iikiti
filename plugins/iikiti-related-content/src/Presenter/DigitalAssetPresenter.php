<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Presenter;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\RelatedContent\Contract\RelatedItemPresenterInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedItemView;
use iikiti\Extension\RelatedContent\Service\DbObjectTypeResolver;
use iikiti\Extension\RelatedContent\Service\PropertyTextHelper;

final readonly class DigitalAssetPresenter implements RelatedItemPresenterInterface
{
	#[\Override]
	public function supports(string $objectType): bool
	{
		return in_array(strtolower(trim($objectType)), ['uploadeddigitalasset', 'externaldigitalasset'], true);
	}

	#[\Override]
	public function isEligible(DbObject $object): bool
	{
		return $object instanceof AbstractDigitalAsset;
	}

	#[\Override]
	public function presentMany(array $objects): array
	{
		$views = [];
		foreach ($objects as $object) {
			if (!$object instanceof AbstractDigitalAsset) {
				continue;
			}
			$id = (int) ($object->getId() ?? 0);
			if ($id <= 0) {
				continue;
			}
			$title = trim($object->getTitle());
			if ('' === $title) {
				$title = trim($object->getOriginalName() ?? '');
			}
			if ('' === $title) {
				$title = PropertyTextHelper::readString($object, 'asset_title')
					?? PropertyTextHelper::readString($object, 'asset_original_name')
					?? sprintf('Document #%d', $id);
			}
			$excerpt = PropertyTextHelper::readString($object, 'description')
				?? PropertyTextHelper::readString($object, 'default_caption')
				?? '';
			$mime = trim($object->getMimeType());
			$isImage = str_starts_with(strtolower($mime), 'image/');
			$token = trim($object->getPublicToken());
			$url = '' !== $token ? '/assets/'.$token : '/assets/'.$id;

			$views[$id] = new RelatedItemView(
				id: $id,
				type: DbObjectTypeResolver::resolve($object),
				title: mb_substr($title, 0, 200),
				url: $url,
				imageAssetId: $isImage ? $id : null,
				excerpt: mb_substr(trim(strip_tags($excerpt)), 0, 300),
				meta: [
					'mimeType' => '' !== $mime ? $mime : null,
					'thumbnailUrl' => $isImage && '' !== $token ? '/assets/'.$token.'?variant=thumbnail' : null,
				],
			);
		}

		return $views;
	}
}
