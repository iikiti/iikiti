<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Comments;

use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\Comments\Service\CommentSerializer;
use PHPUnit\Framework\TestCase;

final class CommentSerializerTest extends TestCase
{
	public function testPublicSerializationStripsPiiAndRedactsDeletedTombstones(): void
	{
		$comment = new Comment();
		$comment->setSiteId(1);
		$comment->setCreatorId(0);
		$comment->setCreatedDate(new \DateTimeImmutable('2026-12-05T12:00:00+00:00'));
		$comment->setTargetId(42);
		$comment->setTargetType('page');
		$comment->setAuthorName('Alice');
		$comment->setAuthorEmail('alice@example.com');
		$comment->setAuthorUrl('https://alice.example');
		$comment->setBodyHtml('<p>Hello</p>');
		$comment->setBodyText('Hello');
		$comment->setIpHash('secret-ip-hash');
		$comment->setSpamSignals([['layer' => 'honeypot']]);
		$comment->setStatus(Comment::STATUS_APPROVED);

		$serializer = new CommentSerializer();
		$public = $serializer->serializePublic($comment);

		self::assertArrayNotHasKey('authorEmail', $public);
		self::assertArrayNotHasKey('ipHash', $public);
		self::assertArrayNotHasKey('spamSignals', $public);
		self::assertSame('Alice', $public['authorName']);
		self::assertSame('<p>Hello</p>', $public['bodyHtml']);
		self::assertFalse($public['deleted']);

		$comment->markDeleted();
		self::assertNull($comment->getAuthorEmail());
		self::assertNull($comment->getAuthorName());
		self::assertNull($comment->getBodyHtml());

		$deletedPublic = $serializer->serializePublic($comment);
		self::assertTrue($deletedPublic['deleted']);
		self::assertNull($deletedPublic['authorName']);
		self::assertSame('<p><em>[Comment deleted]</em></p>', $deletedPublic['bodyHtml']);
	}
}
