<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_style_guides')]
#[ORM\UniqueConstraint(name: 'uniq_ch_style_guides_site_locale', columns: ['site_id', 'locale'])]
class ContentHealthStyleGuide
{
	public const FORMALITY_FORMAL = 'formal';
	public const FORMALITY_NEUTRAL = 'neutral';
	public const FORMALITY_CONVERSATIONAL = 'conversational';

	/** @var list<string> */
	public const ALLOWED_FORMALITIES = [
		self::FORMALITY_FORMAL,
		self::FORMALITY_NEUTRAL,
		self::FORMALITY_CONVERSATIONAL,
	];

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $locale = '';

	#[ORM\Column(name: 'brand_voice_summary', type: Types::TEXT)]
	private string $brandVoiceSummary = '';

	#[ORM\Column(name: 'target_audience', type: Types::STRING, length: 255)]
	private string $targetAudience = '';

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $formality = self::FORMALITY_NEUTRAL;

	#[ORM\Column(name: 'reading_level_target', type: Types::SMALLINT, nullable: true)]
	private ?int $readingLevelTarget = null;

	#[ORM\Column(name: 'max_sentence_words', type: Types::SMALLINT, nullable: true)]
	private ?int $maxSentenceWords = null;

	#[ORM\Column(name: 'max_exclamation_per_100_words', type: Types::SMALLINT, nullable: true)]
	private ?int $maxExclamationPer100Words = null;

	#[ORM\Column(name: 'disallow_all_caps', type: Types::BOOLEAN)]
	private bool $disallowAllCaps = false;

	#[ORM\Column(name: 'passive_voice_max_pct', type: Types::SMALLINT, nullable: true)]
	private ?int $passiveVoiceMaxPct = null;

	/** @var list<string> */
	#[ORM\Column(name: 'tone_traits', type: Types::JSON)]
	private array $toneTraits = [];

	/** @var list<string> */
	#[ORM\Column(name: 'dos_list', type: Types::JSON)]
	private array $dosList = [];

	/** @var list<string> */
	#[ORM\Column(name: 'donts_list', type: Types::JSON)]
	private array $dontsList = [];

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $locale = '')
	{
		$this->siteId = $siteId;
		$this->locale = self::normalizeLocale($locale);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public static function normalizeLocale(?string $locale): string
	{
		if (null === $locale) {
			return '';
		}
		$trimmed = substr(trim($locale), 0, 16);

		return 1 === preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/', $trimmed) ? $trimmed : '';
	}

	public function getId(): ?int
	{
		return null === $this->id ? null : (int) $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getLocale(): string
	{
		return $this->locale;
	}

	public function getBrandVoiceSummary(): string
	{
		return $this->brandVoiceSummary;
	}

	public function setBrandVoiceSummary(string $v): self
	{
		$this->brandVoiceSummary = mb_substr(trim($v), 0, 1000, 'UTF-8');

		return $this->touch();
	}

	public function getTargetAudience(): string
	{
		return $this->targetAudience;
	}

	public function setTargetAudience(string $v): self
	{
		$this->targetAudience = mb_substr(trim($v), 0, 255, 'UTF-8');

		return $this->touch();
	}

	public function getFormality(): string
	{
		return $this->formality;
	}

	public function setFormality(string $v): self
	{
		$normalized = strtolower(trim($v));
		$this->formality = in_array($normalized, self::ALLOWED_FORMALITIES, true) ? $normalized : self::FORMALITY_NEUTRAL;

		return $this->touch();
	}

	public function getReadingLevelTarget(): ?int
	{
		return $this->readingLevelTarget;
	}

	public function setReadingLevelTarget(?int $v): self
	{
		$this->readingLevelTarget = null === $v ? null : max(1, min(18, $v));

		return $this->touch();
	}

	public function getMaxSentenceWords(): ?int
	{
		return $this->maxSentenceWords;
	}

	public function setMaxSentenceWords(?int $v): self
	{
		$this->maxSentenceWords = null === $v ? null : max(5, min(120, $v));

		return $this->touch();
	}

	public function getMaxExclamationPer100Words(): ?int
	{
		return $this->maxExclamationPer100Words;
	}

	public function setMaxExclamationPer100Words(?int $v): self
	{
		$this->maxExclamationPer100Words = null === $v ? null : max(0, min(50, $v));

		return $this->touch();
	}

	public function isDisallowAllCaps(): bool
	{
		return $this->disallowAllCaps;
	}

	public function setDisallowAllCaps(bool $v): self
	{
		$this->disallowAllCaps = $v;

		return $this->touch();
	}

	public function getPassiveVoiceMaxPct(): ?int
	{
		return $this->passiveVoiceMaxPct;
	}

	public function setPassiveVoiceMaxPct(?int $v): self
	{
		$this->passiveVoiceMaxPct = null === $v ? null : max(0, min(100, $v));

		return $this->touch();
	}

	/** @return list<string> */
	public function getToneTraits(): array
	{
		return $this->toneTraits;
	}

	/** @param list<string> $traits */
	public function setToneTraits(array $traits): self
	{
		$this->toneTraits = self::sanitizeStringList($traits, 12, 48);

		return $this->touch();
	}

	/** @return list<string> */
	public function getDosList(): array
	{
		return $this->dosList;
	}

	/** @param list<string> $dos */
	public function setDosList(array $dos): self
	{
		$this->dosList = self::sanitizeStringList($dos, 15, 200);

		return $this->touch();
	}

	/** @return list<string> */
	public function getDontsList(): array
	{
		return $this->dontsList;
	}

	/** @param list<string> $donts */
	public function setDontsList(array $donts): self
	{
		$this->dontsList = self::sanitizeStringList($donts, 15, 200);

		return $this->touch();
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $v): self
	{
		$this->enabled = $v;

		return $this->touch();
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'locale' => $this->locale,
			'brandVoiceSummary' => $this->brandVoiceSummary,
			'targetAudience' => $this->targetAudience,
			'formality' => $this->formality,
			'readingLevelTarget' => $this->readingLevelTarget,
			'maxSentenceWords' => $this->maxSentenceWords,
			'maxExclamationPer100Words' => $this->maxExclamationPer100Words,
			'disallowAllCaps' => $this->disallowAllCaps,
			'passiveVoiceMaxPct' => $this->passiveVoiceMaxPct,
			'toneTraits' => $this->toneTraits,
			'dosList' => $this->dosList,
			'dontsList' => $this->dontsList,
			'enabled' => $this->enabled,
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	/**
	 * @param array<mixed> $items
	 *
	 * @return list<string>
	 */
	private static function sanitizeStringList(array $items, int $maxCount, int $maxLen): array
	{
		$clean = [];
		foreach ($items as $item) {
			if (!is_string($item)) {
				continue;
			}
			$trimmed = mb_substr(trim($item), 0, $maxLen, 'UTF-8');
			if ('' === $trimmed) {
				continue;
			}
			$clean[] = $trimmed;
			if (count($clean) >= $maxCount) {
				break;
			}
		}

		return $clean;
	}

	private function touch(): self
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}
}
