<?php

declare(strict_types=1);

namespace iikiti\CMS\Backup;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Storage destination contract for encrypted DB + DAM backup snapshots.
 */
#[AutoconfigureTag('iikiti.backup_destination')]
interface BackupDestinationInterface
{
	public function getName(): string;

	/** @param resource $stream */
	public function put(string $path, $stream): void;

	/** @return resource */
	public function get(string $path);

	public function exists(string $path): bool;

	/** @return list<string> */
	public function list(string $prefix = ''): array;

	public function delete(string $path): void;

	/** Returns the UTC last-modified timestamp of an artifact, or `null` if unknown. */
	public function lastModified(string $path): ?\DateTimeImmutable;
}
