<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaBackupCodes\Service;

/**
 * Generates cryptographically random single-use MFA backup codes and their
 * PASSWORD_DEFAULT hashes.
 */
final readonly class BackupCodeGenerator
{
	private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	private const DEFAULT_COUNT = 10;

	/**
	 * @param array<string,mixed> $hashOptions
	 */
	public function __construct(
		private array $hashOptions = [],
	) {
	}

	/**
	 * @return array{codes: list<string>, hashes: list<string>}
	 */
	public function generate(int $count = self::DEFAULT_COUNT): array
	{
		$codes = [];
		$hashes = [];
		$alphabetLen = strlen(self::ALPHABET);

		for ($i = 0; $i < $count; ++$i) {
			$raw = '';
			$bytes = random_bytes(8);
			for ($j = 0; $j < 8; ++$j) {
				$raw .= self::ALPHABET[ord($bytes[$j]) % $alphabetLen];
			}
			$formatted = substr($raw, 0, 4).'-'.substr($raw, 4, 4);
			$codes[] = $formatted;
			$hashes[] = password_hash($formatted, PASSWORD_DEFAULT, $this->hashOptions);
		}

		return ['codes' => $codes, 'hashes' => $hashes];
	}
}
