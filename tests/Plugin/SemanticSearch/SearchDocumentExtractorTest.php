<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Entity\SearchIndexField;
use iikiti\CMS\Search\Enum\SearchFieldSourceType;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\Extension\SemanticSearch\Indexing\SearchDocumentExtractor;
use PHPUnit\Framework\TestCase;

final class SearchDocumentExtractorTest extends TestCase
{
	public function testExtractsPublishedBlockTreeAndExcludesDraftsAndSecrets(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->method('fetchAssociative')->willReturn([
			'id' => 12,
			'type' => 'Page',
		]);
		$connection->expects(self::once())->method('fetchAllAssociative')->with(
			self::callback(static fn (string $sql): bool => str_contains($sql, 'secret = FALSE')),
			['id' => 12],
		)->willReturn([
			['name' => 'title', 'value' => json_encode('Customer Help')],
			['name' => 'dynamic_blocks', 'value' => json_encode([
				'blocks' => [
					['type' => 'heading', 'text' => 'Returns & Exchanges'],
					['type' => 'text', 'content' => '<p>Items may be returned within <strong>30 days</strong>.</p><script>alert(1)</script>'],
				],
			])],
			['name' => 'dynamic_blocks_draft', 'value' => json_encode([
				'blocks' => [['type' => 'text', 'text' => 'SECRET DRAFT TEXT']],
			])],
		]);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$extractor = new SearchDocumentExtractor($em, new DatabaseTableNameResolver($connection, 'cms'));
		$index = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		$index->addField(new SearchIndexField('title', SearchFieldSourceType::Property, 'title'));

		$text = $extractor->extract($index, 'Page', 12);

		self::assertStringContainsString('Customer Help', $text);
		self::assertStringContainsString('Returns & Exchanges', $text);
		self::assertStringContainsString('Items may be returned within 30 days.', $text);
		self::assertStringNotContainsString('alert(1)', $text);
		self::assertStringNotContainsString('SECRET DRAFT TEXT', $text);
	}

	public function testExtractsDamAssetMetadataTagsExtractedTextAndVisualCaption(): void
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('fetchAssociative')->willReturn([
			'id' => 44,
			'type' => 'UploadedDigitalAsset',
			'asset_title' => 'Retreat Group Photo',
			'asset_original_name' => 'IMG_4021.jpg',
			'asset_mime_type' => 'image/jpeg',
			'asset_visibility' => 'public',
			'asset_folder_id' => 9,
		]);
		$connection->method('fetchOne')->willReturn('Company Offsite 2026');
		$connection->method('fetchAllAssociative')->willReturn([
			['name' => 'default_alt', 'value' => json_encode(['translations' => ['en-US' => 'Team hiking in pine forest']])],
			['name' => 'tags', 'value' => json_encode(['retreat', 'outdoor'])],
			['name' => 'ai_visual_caption', 'value' => json_encode('Twelve coworkers smiling outdoors by a mountain lake.')],
			['name' => 'extracted_text', 'value' => json_encode('Annual summit itinerary')],
		]);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$extractor = new SearchDocumentExtractor($em, new DatabaseTableNameResolver($connection, 'cms'));
		$text = $extractor->extract(new SearchIndex('frontend', 'Frontend'), 'UploadedDigitalAsset', 44);

		self::assertStringContainsString('Retreat Group Photo', $text);
		self::assertStringContainsString('Company Offsite 2026', $text);
		self::assertStringContainsString('Team hiking in pine forest', $text);
		self::assertStringContainsString('retreat', $text);
		self::assertStringContainsString('Twelve coworkers smiling outdoors by a mountain lake.', $text);
		self::assertStringContainsString('Annual summit itinerary', $text);
	}

	public function testSkipsSensitiveObjectsPrivateExpiredAssetsAndExtractsLocalizedBlocks(): void
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('fetchAssociative')->willReturnCallback(static function (string $sql, array $params): array {
			return match ($params['id']) {
				70 => ['id' => 70, 'type' => 'UploadedDigitalAsset', 'asset_title' => 'Private Memo', 'asset_visibility' => 'private'],
				71 => [
					'id' => 71,
					'type' => 'UploadedDigitalAsset',
					'asset_title' => 'Expired Memo',
					'asset_visibility' => 'public',
					'asset_expiry_action' => 'make_private',
					'asset_expires_at' => '2020-01-01 00:00:00',
				],
				default => ['id' => 15, 'type' => 'Page'],
			};
		});
		$connection->method('fetchAllAssociative')->willReturn([
			['name' => 'dynamic_blocks', 'value' => json_encode([
				'blocks' => [
					['type' => 'heading', 'text' => ['translations' => ['en-US' => 'Localized Heading']]],
					['type' => 'text', 'content' => ['segments' => [['text' => 'Segment A'], ['text' => 'Segment B']]]],
				],
			])],
		]);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);
		$extractor = new SearchDocumentExtractor($em, new DatabaseTableNameResolver($connection, 'cms'));

		$frontend = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);
		$admin = new SearchIndex('admin', 'Admin', SearchIndexType::Admin);

		self::assertSame('', $extractor->extract($admin, 'user', 5));
		self::assertSame('', $extractor->extract($admin, 'apitoken', 6));
		self::assertSame('', $extractor->extract($frontend, 'UploadedDigitalAsset', 70, allowPrivateAssets: true));
		self::assertSame('', $extractor->extract($frontend, 'UploadedDigitalAsset', 71, allowPrivateAssets: true));
		self::assertSame('', $extractor->extract($admin, 'UploadedDigitalAsset', 70, allowPrivateAssets: false));
		self::assertStringContainsString('Private Memo', $extractor->extract($admin, 'UploadedDigitalAsset', 70, allowPrivateAssets: true));

		$localizedPageText = $extractor->extract($frontend, 'Page', 15);
		self::assertStringContainsString('Localized Heading', $localizedPageText);
		self::assertStringContainsString('Segment A Segment B', $localizedPageText);
	}
}
