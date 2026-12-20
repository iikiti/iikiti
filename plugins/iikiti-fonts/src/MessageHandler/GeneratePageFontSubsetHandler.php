<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\Fonts\Entity\FontFamily;
use iikiti\Extension\Fonts\Message\GeneratePageFontSubsetMessage;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;
use iikiti\Extension\Fonts\Service\PageGlyphSubsetter;
use iikiti\Extension\Fonts\Service\Woff2Subsetter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Generates and stores a bounded per-page exact glyph WOFF2 subset.
 * Re-validates message bounds, site scope, token integrity, and codepoint
 * scalar ranges; updates `variants` under a per-family lock to prevent lost updates.
 */
#[AsMessageHandler]
final readonly class GeneratePageFontSubsetHandler
{
	public function __construct(
		private FontFamilyRepository $repository,
		private EntityManagerInterface $em,
		private AssetStorageInterface $storage,
		private Woff2Subsetter $subsetter,
		private ?LockFactory $lockFactory = null,
	) {
	}

	public function __invoke(GeneratePageFontSubsetMessage $message): void
	{
		if (
			$message->familyId <= 0 ||
			$message->siteId < 0 ||
			1 !== preg_match('/^[a-f0-9]{64}$/D', $message->token) ||
			1 !== preg_match('/^[a-f0-9]{64}$/D', $message->variantSha256) ||
			[] === $message->codepoints ||
			count($message->codepoints) > PageGlyphSubsetter::MAX_CODEPOINTS
		) {
			return;
		}

		// Validate every codepoint is a valid non-surrogate Unicode scalar value >= 0x20.
		foreach ($message->codepoints as $cp) {
			if ($cp < 0x20 || ($cp >= 0xD800 && $cp <= 0xDFFF) || $cp > 0x10FFFF) {
				return;
			}
		}

		$computed = PageGlyphSubsetter::computeToken($message->siteId, $message->variantSha256, $message->codepoints);
		if (!hash_equals($computed['token'], $message->token)) {
			return;
		}

		$family = $this->repository->find($message->familyId);
		if (!$family instanceof FontFamily || !$family->isActive() || FontFamily::SUBSET_PAGE_EXACT !== $family->getSubsetMode()) {
			return;
		}
		if (FontFamily::SCOPE_SITE === $family->getScopeType() && $family->getScopeId() !== $message->siteId) {
			return;
		}

		$sourceBytes = null;
		foreach ($family->getVariants() as $variant) {
			if (($variant['id'] ?? '') !== $message->variantId || ($variant['sha256'] ?? '') !== $message->variantSha256) {
				continue;
			}
			foreach (is_array($variant['pageSubsets'] ?? null) ? $variant['pageSubsets'] : [] as $existing) {
				if (is_array($existing) && ($existing['token'] ?? '') === $message->token && (int) ($existing['siteId'] ?? -1) === $message->siteId) {
					return;
				}
			}
			$fullKey = (string) ($variant['fullStorageKey'] ?? '');
			if ('' === $fullKey || !$this->storage->exists($fullKey)) {
				return;
			}
			$stream = $this->storage->readStream($fullKey);
			$read = stream_get_contents($stream);
			fclose($stream);
			if (false === $read || '' === $read) {
				return;
			}
			$sourceBytes = $read;
			break;
		}

		if (null === $sourceBytes) {
			return;
		}

		// Run pyftsubset outside any lock so workers do not block each other.
		$result = $this->subsetter->generateExactSubset($sourceBytes, $message->token, $message->codepoints);
		if (null === $result) {
			return;
		}

		$lock = $this->lockFactory?->createLock('fonts_family_'.$message->familyId, ttl: 15.0);
		$lock?->acquire(blocking: true);
		try {
			$this->em->refresh($family);
			$variants = $family->getVariants();
			$updated = false;
			$evictedKeys = [];

			foreach ($variants as $idx => $variant) {
				if (($variant['id'] ?? '') !== $message->variantId || ($variant['sha256'] ?? '') !== $message->variantSha256) {
					continue;
				}

				$pageSubsets = is_array($variant['pageSubsets'] ?? null) ? $variant['pageSubsets'] : [];
				foreach ($pageSubsets as $existing) {
					if (is_array($existing) && ($existing['token'] ?? '') === $message->token && (int) ($existing['siteId'] ?? -1) === $message->siteId) {
						return;
					}
				}

				$pageSubsets[] = [
					'siteId' => $message->siteId,
					'token' => $message->token,
					'storageKey' => $result['storageKey'],
					'codepointsHash' => $message->codepointsHash,
					'bytes' => $result['bytes'],
					'lastUsedAt' => time(),
				];

				if (count($pageSubsets) > PageGlyphSubsetter::MAX_SUBSETS_PER_VARIANT) {
					usort($pageSubsets, static fn (array $a, array $b): int => ((int) ($a['lastUsedAt'] ?? 0)) <=> ((int) ($b['lastUsedAt'] ?? 0)));
					$evicted = array_splice($pageSubsets, 0, count($pageSubsets) - PageGlyphSubsetter::MAX_SUBSETS_PER_VARIANT);
					foreach ($evicted as $old) {
						if (is_string($old['storageKey'] ?? null) && '' !== $old['storageKey']) {
							$evictedKeys[] = $old['storageKey'];
						}
					}
				}

				$variants[$idx]['pageSubsets'] = array_values($pageSubsets);
				$updated = true;
				break;
			}

			if ($updated) {
				$family->setVariants($variants);
				$family->touchUpdatedAt();
				$this->em->flush();
				$this->repository->invalidateCaches();

				if ([] !== $evictedKeys) {
					$referenced = $this->repository->collectReferencedStorageKeys();
					foreach ($evictedKeys as $oldKey) {
						if (!isset($referenced[$oldKey])) {
							try {
								$this->storage->delete($oldKey);
							} catch (\Throwable) {
								// Best-effort cleanup.
							}
						}
					}
				}
			}
		} finally {
			$lock?->release();
		}
	}
}
