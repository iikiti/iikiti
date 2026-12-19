<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'web_push_subscription_topics')]
#[ORM\Index(name: 'idx_web_push_sub_topics_topic', columns: ['topic_id', 'subscription_id'])]
class WebPushSubscriptionTopic
{
	#[ORM\Id]
	#[ORM\Column(name: 'subscription_id', type: Types::BIGINT)]
	private int $subscriptionId;

	#[ORM\Id]
	#[ORM\Column(name: 'topic_id', type: Types::BIGINT)]
	private int $topicId;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $subscriptionId, int $topicId)
	{
		$this->subscriptionId = $subscriptionId;
		$this->topicId = $topicId;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getSubscriptionId(): int
	{
		return $this->subscriptionId;
	}

	public function getTopicId(): int
	{
		return $this->topicId;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
