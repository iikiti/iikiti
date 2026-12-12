<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Communications\Repository\EmailTemplateRepository;

#[ORM\Entity(repositoryClass: EmailTemplateRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('email_template')]
class EmailTemplate extends DbObject
{
	public const string KIND_LAYOUT = 'layout';
	public const string KIND_MESSAGE = 'message';

	#[ORM\Column(name: 'comm_template_kind', type: Types::STRING, length: 16, nullable: true)]
	private ?string $kind = self::KIND_MESSAGE;

	#[ORM\Column(name: 'comm_template_layout_id', type: Types::BIGINT, nullable: true)]
	private ?int $layoutId = null;

	#[ORM\Column(name: 'comm_template_sender_key', type: Types::STRING, length: 64, nullable: true)]
	private ?string $senderKey = null;

	#[ORM\Column(name: 'comm_template_subject', type: Types::STRING, length: 255, nullable: true)]
	private ?string $subject = null;

	#[ORM\Column(name: 'comm_template_preheader', type: Types::STRING, length: 255, nullable: true)]
	private ?string $preheader = null;

	public function getKind(): string
	{
		return $this->kind ?? self::KIND_MESSAGE;
	}

	public function setKind(string $kind): static
	{
		$this->kind = $kind;

		return $this;
	}

	public function getLayoutId(): ?int
	{
		return $this->layoutId;
	}

	public function setLayoutId(?int $layoutId): static
	{
		$this->layoutId = $layoutId;

		return $this;
	}

	public function getSenderKey(): ?string
	{
		return $this->senderKey;
	}

	public function setSenderKey(?string $senderKey): static
	{
		$this->senderKey = $senderKey;

		return $this;
	}

	public function getSubject(): ?string
	{
		return $this->subject;
	}

	public function setSubject(?string $subject): static
	{
		$this->subject = $subject;

		return $this;
	}

	public function getPreheader(): ?string
	{
		return $this->preheader;
	}

	public function setPreheader(?string $preheader): static
	{
		$this->preheader = $preheader;

		return $this;
	}
}
