<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Integration;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.forms.integration_provider')]
interface FormIntegrationProviderInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	public function getDescription(): string;

	/** Optional ConnectedAccountProviderInterface key (e.g., 'constant_contact', 'zapier'). */
	public function getConnectedAccountProviderKey(): ?string;

	/** @return array<string,mixed> */
	public function getConfigSchema(): array;

	public function dispatch(FormIntegrationDispatchContext $context): FormIntegrationResult;
}
