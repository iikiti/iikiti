<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Settings;

use iikiti\CMS\Settings\Schema\RuntimeVisibility;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsSchemaRegistry;
use iikiti\CMS\Settings\SettingsSecretFilter;

/**
 * Compiles fail-closed, secret-filtered application settings projections for
 * enrolled Remote Site Runtimes.
 *
 * Only schemas explicitly marked {@see RuntimeVisibility::SharedReadOnly} or
 * {@see RuntimeVisibility::SiteScopedSecret} are ever exported. All ungranted
 * `sensitive: true` fields are stripped via {@see SettingsSecretFilter}.
 * Explicitly granted `SiteScopedSecret` values are restricted to declared
 * `sensitive: true` fields, sealed to the runtime's X25519 public key, and
 * included in the ETag hash.
 */
final readonly class SiteSettingsProjectionBuilder
{
	public function __construct(
		private SettingsSchemaRegistry $schemaRegistry,
		private SettingsSecretFilter $secretFilter,
	) {
	}

	/**
	 * @param array<string, array<string, mixed>>  $applicationValuesByNamespace
	 * @param array<string, array<string, string>> $grantedPlaintextSecretsByNamespace namespace => [key => plaintext]
	 *
	 * @return array<string, array{payload: array<string, mixed>, sealedSecrets: array<string, string>, etag: string}>
	 */
	public function buildProjection(
		int $projectionVersion,
		array $applicationValuesByNamespace,
		?string $runtimeX25519PublicKeyBase64 = null,
		array $grantedPlaintextSecretsByNamespace = [],
	): array {
		$output = [];
		$runtimeBoxPk = null;
		if (null !== $runtimeX25519PublicKeyBase64 && '' !== $runtimeX25519PublicKeyBase64) {
			$decoded = base64_decode($runtimeX25519PublicKeyBase64, true);
			if (false !== $decoded && SODIUM_CRYPTO_BOX_PUBLICKEYBYTES === strlen($decoded)) {
				$runtimeBoxPk = $decoded;
			}
		}

		foreach ($this->schemaRegistry->all() as $schema) {
			if (RuntimeVisibility::None === $schema->runtimeVisibility || !$schema->supportsScope(SettingsScope::Application)) {
				continue;
			}

			$raw = array_merge($schema->defaults(), $applicationValuesByNamespace[$schema->namespace] ?? []);
			$safe = $this->secretFilter->redactForSnapshot($schema, $raw);
			$sealed = [];

			if (RuntimeVisibility::SiteScopedSecret === $schema->runtimeVisibility && null !== $runtimeBoxPk) {
				$fieldsByKey = $schema->fieldsByKey();
				$granted = $grantedPlaintextSecretsByNamespace[$schema->namespace] ?? [];
				foreach ($granted as $secretKey => $plaintext) {
					$field = $fieldsByKey[$secretKey] ?? null;
					if (null === $field || !$field->sensitive || '' === $plaintext) {
						continue;
					}
					$sealed[$secretKey] = base64_encode(sodium_crypto_box_seal($plaintext, $runtimeBoxPk));
					sodium_memzero($plaintext);
				}
			}

			ksort($sealed);
			$hashInput = json_encode(['payload' => $safe, 'sealed' => $sealed], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
			$hash = hash('sha256', $hashInput);
			$output[$schema->namespace] = [
				'payload' => $safe,
				'sealedSecrets' => $sealed,
				'etag' => sprintf('W/"cp-proj-%s-v%d-%s"', $schema->namespace, $projectionVersion, substr($hash, 0, 12)),
			];
		}

		ksort($output);

		return $output;
	}
}
