<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\Feeds;

use iikiti\Extension\Feeds\Entity\PodcastShow;
use iikiti\Extension\Feeds\Service\AtomFeedGenerator;
use iikiti\Extension\Feeds\Service\PodcastFeedGenerator;
use iikiti\Extension\Feeds\Service\RssFeedGenerator;
use PHPUnit\Framework\TestCase;

final class FeedsAndPodcastGeneratorTest extends TestCase
{
	public function testGeneratesRssAtomAndPodcastFeeds(): void
	{
		$rss = (new RssFeedGenerator())->generate(
			'Acme Blog',
			'https://acme.example/',
			'https://acme.example/feed.xml',
			'Latest posts',
			'en',
			[
				['title' => 'Hello World', 'link' => 'https://acme.example/hello', 'description' => 'First post'],
			],
		);
		self::assertStringContainsString('<rss version="2.0"', $rss);
		self::assertStringContainsString('Hello World', $rss);

		$atom = (new AtomFeedGenerator())->generate(
			'Acme Blog',
			'https://acme.example/',
			'https://acme.example/atom.xml',
			'Latest posts',
			[
				['title' => 'Hello Atom', 'link' => 'https://acme.example/hello'],
			],
		);
		self::assertStringContainsString('xmlns="http://www.w3.org/2005/Atom"', $atom);
		self::assertStringContainsString('Hello Atom', $atom);

		$show = new PodcastShow();
		$show->setSlug('tech-talk');
		$show->setShowTitle('Acme Tech Talk');
		$show->setDescription('Weekly engineering podcast');
		$show->setAuthor('Acme Team');
		$show->setArtworkUrl('https://acme.example/cover.jpg');
		$show->setCategories(['Technology']);
		$show->setLocked(true);

		$podcastGen = new PodcastFeedGenerator();
		$episodes = [
			[
				'title' => 'Episode 1',
				'link' => 'https://acme.example/podcasts/ep-1',
				'guid' => 'ep-1',
				'description' => 'Pilot episode',
				'audioUrl' => 'https://acme.example/audio/ep1.mp3',
				'audioLength' => 12345678,
				'audioMimeType' => 'audio/mpeg',
				'pubDate' => '2026-12-12T10:00:00Z',
				'duration' => '00:32:15',
				'season' => 1,
				'episodeNumber' => 1,
			],
		];

		self::assertSame([], $podcastGen->validateShow($show, $episodes));
		$xml = $podcastGen->generate($show, 'https://acme.example/', 'https://acme.example/podcasts/tech-talk.xml', $episodes);
		self::assertStringContainsString('xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd"', $xml);
		self::assertStringContainsString('xmlns:podcast="https://podcastindex.org/namespace/1.0"', $xml);
		self::assertStringContainsString('audio/mpeg', $xml);
		self::assertStringContainsString('<podcast:locked>yes</podcast:locked>', $xml);
	}
}
