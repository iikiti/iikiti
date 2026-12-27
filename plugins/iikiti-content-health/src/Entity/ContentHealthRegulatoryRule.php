<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_regulatory_rules')]
#[ORM\Index(name: 'idx_ch_reg_rules_site_enabled', columns: ['site_id', 'enabled', 'priority', 'id'])]
class ContentHealthRegulatoryRule
{
	public const KIND_PROHIBITED_CLAIM = 'prohibited_claim';
	public const KIND_REQUIRED_DISCLAIMER = 'required_disclaimer';

	/** @var list<string> */
	public const ALLOWED_KINDS = [
		self::KIND_PROHIBITED_CLAIM,
		self::KIND_REQUIRED_DISCLAIMER,
	];

	public const SEVERITY_ERROR = 'error';
	public const SEVERITY_WARNING = 'warning';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $locale = '';

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(name: 'rule_kind', type: Types::STRING, length: 32)]
	private string $ruleKind = self::KIND_PROHIBITED_CLAIM;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $severity = self::SEVERITY_ERROR;

	#[ORM\Column(name: 'content_type', type: Types::STRING, length: 64)]
	private string $contentType = '*';

	#[ORM\Column(name: 'path_prefix', type: Types::STRING, length: 255, nullable: true)]
	private ?string $pathPrefix = null;

	/** @var list<string> */
	#[ORM\Column(name: 'trigger_phrases', type: Types::JSON)]
	private array $triggerPhrases = [];

	#[ORM\Column(name: 'required_disclaimer_text', type: Types::TEXT, nullable: true)]
	private ?string $requiredDisclaimerText = null;

	/** @var list<string> */
	#[ORM\Column(name: 'disclaimer_match_phrases', type: Types::JSON)]
	private array $disclaimerMatchPhrases = [];

	#[ORM\Column(type: Types::STRING, length: 300)]
	private string $rationale = '';

	#[ORM\Column(type: Types::INTEGER)]
	private int $priority = 100;

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $name, string $ruleKind = self::KIND_PROHIBITED_CLAIM)
	{
		$this->siteId = $siteId;
		$this->name = mb_substr(trim($name), 0, 120, 'UTF-8');
		$this->setRuleKind($ruleKind);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->createdAt = $now;
		$this->updatedAt = $now;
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

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = mb_substr(trim($name), 0, 120, 'UTF-8');

		return $this->touch();
	}

	public function getRuleKind(): string
	{
		return $this->ruleKind;
	}

	public function setRuleKind(string $kind): self
	{
		$normalized = strtolower(trim($kind));
		$this->ruleKind = in_array($normalized, self::ALLOWED_KINDS, true) ? $normalized : self::KIND_PROHIBITED_CLAIM;

		return $this->touch();
	}

	public function getSeverity(): string
	{
		return $this->severity;
	}

	public function setSeverity(string $severity): self
	{
		$normalized = strtolower(trim($severity));
		$this->severity = self::SEVERITY_WARNING === $normalized ? self::SEVERITY_WARNING : self::SEVERITY_ERROR;

		return $this->touch();
	}

	public function getContentType(): string
	{
		return $this->contentType;
	}

	public function setContentType(string $v): self
	{
		$trimmed = strtolower(trim($v));
		$this->contentType = '' !== $trimmed ? substr($trimmed, 0, 64) : '*';

		return $this->touch();
	}

	public function getPathPrefix(): ?string
	{
		return $this->pathPrefix;
	}

	public function setPathPrefix(?string $v): self
	{
		if (null === $v || '' === trim($v)) {
			$this->pathPrefix = null;
		} else {
			$this->pathPrefix = substr('/'.ltrim(trim($v), '/'), 0, 255);
		}

		return $this->touch();
	}

	/** @return list<string> */
	public function getTriggerPhrases(): array
	{
		return $this->triggerPhrases;
	}

	/** @param array<mixed> $phrases */
	public function setTriggerPhrases(array $phrases): self
	{
		$this->triggerPhrases = self::sanitizePhrases($phrases, 30, 120);

		return $this->touch();
	}

	public function getRequiredDisclaimerText(): ?string
	{
		return $this->requiredDisclaimerText;
	}

	public function setRequiredDisclaimerText(?string $v): self
	{
		$trimmed = null === $v ? '' : mb_substr(trim($v), 0, 2000, 'UTF-8');
		$this->requiredDisclaimerText = '' !== $trimmed ? $trimmed : null;

		return $this->touch();
	}

	/** @return list<string> */
	public function getDisclaimerMatchPhrases(): array
	{
		return $this->disclaimerMatchPhrases;
	}

	/** @param array<mixed> $phrases */
	public function setDisclaimerMatchPhrases(array $phrases): self
	{
		$this->disclaimerMatchPhrases = self::sanitizePhrases($phrases, 20, 240);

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

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): self
	{
		$this->priority = max(1, min(1000, $priority));

		return $this->touch();
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;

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
			'name' => $this->name,
			'ruleKind' => $this->ruleKind,
			'severity' => $this->severity,
			'contentType' => $this->contentType,
			'pathPrefix' => $this->pathPrefix,
			'triggerPhrases' => $this->triggerPhrases,
			'requiredDisclaimerText' => $this->requiredDisclaimerText,
			'disclaimerMatchPhrases' => $this->disclaimerMatchPhrases,
			'rationale' => $this->rationale,
			'priority' => $this->priority,
			'enabled' => $this->enabled,
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	/**
	 * @param array<mixed> $items
	 *
	 * @return list<string>
	 */
	private static function sanitizePhrases(array $items, int $maxCount, int $maxLen): array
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
