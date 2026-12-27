<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Map;

use iikiti\Extension\Directory\Entity\DirectoryDefinition;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Pluggable SPI for interactive map tile/rendering providers used by `directory_map`.
 */
#[AutoconfigureTag('iikiti.directory.map_provider')]
interface DirectoryMapProviderInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	public function getConsentServiceKey(): string;

	/** @return list<string> */
	public function getExternalOrigins(): array;

	/** @return array<string,mixed> */
	public function getClientConfig(DirectoryDefinition $directory): array;
}
