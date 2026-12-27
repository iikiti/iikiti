<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Contract;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\TranslationJob;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Modular provider SPI for external TMS / MT connectors (e.g. DeepL, Crowdin).
 * Third-party plugins implement this interface and ship as separate opt-in plugins.
 */
#[AutoconfigureTag('iikiti.translation.connector')]
interface TranslationConnectorInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	public function supportsAsyncWebhook(): bool;

	public function supportsGlossarySync(): bool;

	/**
	 * @param array<string, mixed> $binding
	 *
	 * @return array{ok: bool, message: string}
	 */
	public function testConnection(Site $site, array $binding): array;

	/**
	 * @param array<string, mixed>                                                                                   $binding
	 * @param array{format: string, content: string, sourceHash: string, sourceLocale: string, targetLocale: string} $bundle
	 *
	 * @return array{ok: bool, externalRef: ?string, state: string, error: ?string}
	 */
	public function pushJob(Site $site, TranslationJob $job, array $bundle, array $binding): array;

	/**
	 * @param array<string, mixed> $syncRow
	 * @param array<string, mixed> $binding
	 *
	 * @return array{ready: bool, format: string, content: ?string, error: ?string}
	 */
	public function pollSync(Site $site, array $syncRow, array $binding): array;

	/**
	 * @param array<string, mixed> $binding
	 *
	 * @return array{event: string, externalRef: ?string}|null
	 */
	public function verifyAndParseWebhook(Request $request, Site $site, array $binding): ?array;
}
