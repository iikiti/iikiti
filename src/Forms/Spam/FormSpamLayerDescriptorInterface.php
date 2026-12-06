<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Spam;

/**
 * Optional metadata contract for FormSpamLayerInterface implementations so
 * admin APIs and UIs can list all active local and remote spam layers.
 */
interface FormSpamLayerDescriptorInterface
{
	public function getLabel(): string;

	public function getDescription(): string;

	public function isRemote(): bool;

	public function getPluginSlug(): ?string;

	public function isConfiguredForSite(int $siteId): bool;
}
