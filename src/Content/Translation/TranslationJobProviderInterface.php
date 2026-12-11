<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Translation;

use iikiti\CMS\Entity\Object\TranslationJob;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point for plugins (e.g. AI authoring, TMS connectors) that fulfil
 * {@see TranslationJob} requests created by core or bulk content operations.
 */
#[AutoconfigureTag('iikiti.translation_job_provider')]
interface TranslationJobProviderInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	public function supports(?string $sourceLocale, string $targetLocale): bool;

	public function dispatch(TranslationJob $job): void;
}
