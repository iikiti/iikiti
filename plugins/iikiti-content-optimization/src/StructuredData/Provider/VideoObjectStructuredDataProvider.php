<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class VideoObjectStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'video_object';
	}

	public function label(): string
	{
		return 'Video';
	}

	public function description(): string
	{
		return 'VideoObject with thumbnail, upload date, duration, and content/embed URLs.';
	}

	public function schemaTypes(): array
	{
		return ['VideoObject'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$name = $this->str($data, 'name', $context->pageTitle);
		$uploadDate = $this->str($data, 'uploadDate');
		if ('' === $name || '' === $uploadDate) {
			return [];
		}

		$node = [
			'@type' => 'VideoObject',
			'@id' => $context->canonicalUrl.'#video',
			'name' => $name,
			'uploadDate' => $uploadDate,
		];
		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		$thumbnail = $this->resolveUrl($this->str($data, 'thumbnailUrl', $context->openGraphImage()), $context);
		if ('' !== $thumbnail) {
			$node['thumbnailUrl'] = $thumbnail;
		}
		$duration = $this->str($data, 'duration');
		if ('' !== $duration) {
			$node['duration'] = $duration;
		}
		$contentUrl = $this->resolveUrl($this->str($data, 'contentUrl'), $context);
		if ('' !== $contentUrl) {
			$node['contentUrl'] = $contentUrl;
		}
		$embedUrl = $this->resolveUrl($this->str($data, 'embedUrl'), $context);
		if ('' !== $embedUrl) {
			$node['embedUrl'] = $embedUrl;
		}

		return [$node];
	}
}
