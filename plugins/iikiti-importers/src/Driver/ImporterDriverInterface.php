<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Driver;

use iikiti\Extension\Importers\Dto\ImportInspectionResult;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Dto\NormalizedImportRecord;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.importer.driver')]
interface ImporterDriverInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	public function getDescription(): string;

	/** @return list<'upload'|'remote_url'> */
	public function getSupportedInputModes(): array;

	/** @return list<string> Lowercase extensions without leading dot (e.g. ['xml', 'wxr', 'zip']). */
	public function getAcceptedExtensions(): array;

	/** @return list<array<string, mixed>> */
	public function getOptionSchema(): array;

	public function inspect(ImportSource $source, ImportOptions $options): ImportInspectionResult;

	/** @return \Generator<int, NormalizedImportRecord> */
	public function streamRecords(ImportSource $source, ImportMapping $mapping, ImportOptions $options): \Generator;
}
