<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Vision;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.semantic_search.image_captioner')]
interface ImageCaptionerInterface
{
	public function supportsProvider(string $provider): bool;

	public function caption(string $imageBytes, string $mimeType, SemanticSearchConfig $config): ?string;
}
