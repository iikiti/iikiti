<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_glossary_terms')]
#[ORM\UniqueConstraint(name: 'uniq_ch_glossary_site_locale_phrase', columns: ['site_id', 'locale', 'normalized_phrase'])]
#[ORM\Index(name: 'idx_ch_glossary_site_enabled', columns: ['site_id', 'enabled', 'locale'])]
class ContentHealthGlossaryTerm
{
	public const RULE_BANNED = 'banned';
	public const RULE_PREFERRED = 'preferred';
	public const RULE_CASE_SENSITIVE = 'case_sensitive';

	/** @var list<string> */
	public const ALLOWED_RULE_TYPES = [
		self::RULE_BANNED,
		self::RULE_PREFERRED,
		self::RULE_CASE_SENSITIVE,
	];

	public const SEVERITY_ERROR = 'error';
	public const SEVERITY_WARNING = 'warning';

	/** @var list<string> */
	public const ALLOWED_CATEGORIES = ['terminology', 'brand', 'inclusive', 'regulatory'];

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $locale = '';

	#[ORM\Column(type: Types::STRING, length: 160)]
	private string $phrase;

	#[ORM\Column(name: 'normalized_phrase', type: Types::STRING, length: 160)]
	private string $normalizedPhrase;

	#[ORM\Column(name: 'preferred_replacement', type: Types::STRING, length: 160, nullable: true)]
	private ?string $preferredReplacement = null;

	#[ORM\Column(name: 'rule_type', type: Types::STRING, length: 24)]
	private string $ruleType = self::RULE_BANNED;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $severity = self::SEVERITY_WARNING;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $category = 'terminology';

	#[ORM\Column(type: Types::STRING, length: 300)]
	private string $rationale = '';

	#[ORM\Column(name: 'case_sensitive', type: Types::BOOLEAN)]
	private bool $caseSensitive = false;

	#[ORM\Column(name: 'whole_word', type: Types::BOOLEAN)]
	private bool $wholeWord = true;

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $phrase, string $locale = '')
	{
		$this->siteId = $siteId;
		$this->locale = ContentHealthStyleGuide::normalizeLocale($locale);
		$clean = mb_substr(trim($phrase), 0, 160, 'UTF-8');
		$this->phrase = $clean;
		$this->normalizedPhrase = self::normalizePhrase($clean);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public static function normalizePhrase(string $phrase): string
	{
		return mb_strtolower(trim($phrase), 'UTF-8');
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

	public function setLocale(string $locale): self
	{
		$this->locale = ContentHealthStyleGuide::normalizeLocale($locale);

		return $this->touch();
	}

	public function getPhrase(): string
	{
		return $this->phrase;
	}

	public function setPhrase(string $phrase): self
	{
		$clean = mb_substr(trim($phrase), 0, 160, 'UTF-8');
		$this->phrase = $clean;
		$this->normalizedPhrase = self::normalizePhrase($clean);

		return $this->touch();
	}

	public function getNormalizedPhrase(): string
	{
		return $this->normalizedPhrase;
	}

	public function getPreferredReplacement(): ?string
	{
		return $this->preferredReplacement;
	}

	public function setPreferredReplacement(?string $v): self
	{
		$trimmed = null === $v ? '' : mb_substr(trim($v), 0, 160, 'UTF-8');
		$this->preferredReplacement = '' !== $trimmed ? $trimmed : null;

		return $this->touch();
	}

	public function getRuleType(): string
	{
		return $this->ruleType;
	}

	public function setRuleType(string $v): self
	{
		$normalized = strtolower(trim($v));
		$this->ruleType = in_array($normalized, self::ALLOWED_RULE_TYPES, true) ? $normalized : self::RULE_BANNED;

		return $this->touch();
	}

	public function getSeverity(): string
	{
		return $this->severity;
	}

	public function setSeverity(string $v): self
	{
		$normalized = strtolower(trim($v));
		$this->severity = self::SEVERITY_ERROR === $normalized ? self::SEVERITY_ERROR : self::SEVERITY_WARNING;

		return $this->touch();
	}

	public function getCategory(): string
	{
		return $this->category;
	}

	public function setCategory(string $v): self
	{
		$normalized = strtolower(trim($v));
		$this->category = in_array($normalized, self::ALLOWED_CATEGORIES, true) ? $normalized : 'terminology';

		return $this->touch();
	}

	public function getRationale(): string
	{
		return $this->rationale;
	}

	public function setRationale(string $v): self
	{
		$this->rationale = mb_substr(trim($v), 0, 300, 'UTF-8');

		return $this->touch();
	}

	public function isCaseSensitive(): bool
	{
		return $this->caseSensitive;
	}

	public function setCaseSensitive(bool $v): self
	{
		$this->caseSensitive = $v;

		return $this->touch();
	}

	public function isWholeWord(): bool
	{
		return $this->wholeWord;
	}

	public function setWholeWord(bool $v): self
	{
		$this->wholeWord = $v;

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

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'locale' => $this->locale,
			'phrase' => $this->phrase,
			'preferredReplacement' => $this->preferredReplacement,
			'ruleType' => $this->ruleType,
			'severity' => $this->severity,
			'category' => $this->category,
			'rationale' => $this->rationale,
			'caseSensitive' => $this->caseSensitive,
			'wholeWord' => $this->wholeWord,
			'enabled' => $this->enabled,
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	private function touch(): self
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}
}
