<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Directory;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Web\CustomContent\CustomContentEntryManager;
use iikiti\Extension\Directory\Crypto\DirectoryOwnerEditTokenSigner;
use iikiti\Extension\Directory\Entity\DirectoryDefinition;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;
use iikiti\Extension\Directory\Map\OsmLeafletMapProvider;
use iikiti\Extension\Directory\Service\DirectoryFieldMapper;
use iikiti\Extension\Directory\Service\DirectoryQueryService;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Service\FormObjectMapper;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class DirectoryCoreServicesTest extends TestCase
{
	public function testFormObjectMapperSkipsStandardForms(): void
	{
		$ref = new \ReflectionClass(CustomContentEntryManager::class);
		$contentEntries = $ref->newInstanceWithoutConstructor();
		$dispatcher = $this->createMock(EventDispatcherInterface::class);
		$dispatcher->expects(self::never())->method('dispatch');

		$form = new FormDefinition(1, 'contact', 'Contact Form');
		$form->setObjectMappings([['enabled' => true, 'targetType' => 'ct_listing', 'fieldMap' => ['title' => 'title']]]);

		$mapper = new FormObjectMapper($contentEntries, $dispatcher);
		self::assertSame(FormDefinition::SUBMISSION_MODE_STANDARD, $form->getSubmissionMode());
		self::assertFalse($form->isContentIntake());
		self::assertSame([], $mapper->mapSubmission($form, ['title' => 'Should Not Map']));
	}

	public function testDirectoryFieldMapperExtractsDotNotationGeoTaxonomyAndMedia(): void
	{
		$profile = new DirectorySubmissionProfile(1, 'jobs', 'Jobs Intake', 10, 'job');
		$profile->setTitleFieldPath('listing.title')
			->setFieldMap(['company.name' => 'company', 'salary' => 'salary'])
			->setMediaMap(['logo' => 'logo_asset'])
			->setGeoMap(['latPath' => 'location.lat', 'lngPath' => 'location.lng', 'targetLatField' => 'lat', 'targetLngField' => 'lng'])
			->setTaxonomyMap(['defaultTermIds' => [5], 'fields' => ['category' => 'job_category']])
			->setSubmitterEmailFieldPath('contact.email');

		$mapper = new DirectoryFieldMapper();
		$result = $mapper->map($profile, [
			'listing' => ['title' => '  Senior Engineer  '],
			'company' => ['name' => 'Acme Corp'],
			'salary' => 150000,
			'location' => ['lat' => 40.7128, 'lng' => -74.0060],
			'category' => [12, 5, 'bad'],
			'contact' => ['email' => '  Owner@Example.COM '],
		], ['logo' => [99]]);

		self::assertSame('Senior Engineer', $result['title']);
		self::assertSame('Acme Corp', $result['values']['company']);
		self::assertSame(99, $result['values']['logo_asset']);
		self::assertSame(40.7128, $result['latitude']);
		self::assertSame(-74.0060, $result['longitude']);
		self::assertSame(40.7128, $result['values']['lat']);
		self::assertSame(-74.0060, $result['values']['lng']);
		self::assertSame([5, 12], $result['termIds']);
		self::assertSame('owner@example.com', $result['submitterEmail']);
	}

	public function testOwnerEditTokenSignerRoundTripAndRotationAndTamperRejection(): void
	{
		$tokenId = str_repeat('a', 32);
		$salt = str_repeat('b', 32);
		$exp = time() + 3600;

		$signerV1 = new DirectoryOwnerEditTokenSigner('secret-v1');
		$token = $signerV1->sign($tokenId, 1, 42, 7, $salt, $exp);
		$parsed = $signerV1->parse($token);

		self::assertNotNull($parsed);
		self::assertSame($tokenId, $parsed['tokenId']);
		self::assertTrue($signerV1->verify($tokenId, 1, 42, 7, $salt, $exp, $parsed['sig']));
		// Cross-site / cross-entry / cross-salt tampering fails closed
		self::assertFalse($signerV1->verify($tokenId, 2, 42, 7, $salt, $exp, $parsed['sig']));
		self::assertFalse($signerV1->verify($tokenId, 1, 43, 7, $salt, $exp, $parsed['sig']));
		self::assertFalse($signerV1->verify($tokenId, 1, 42, 7, str_repeat('c', 32), $exp, $parsed['sig']));

		// Rotating secret accepts previous key
		$signerV2 = new DirectoryOwnerEditTokenSigner('secret-v2,secret-v1');
		self::assertTrue($signerV2->verify($tokenId, 1, 42, 7, $salt, $exp, $parsed['sig']));
	}

	public function testQueryServiceNormalizesAndAllowlistsParams(): void
	{
		$dir = new DirectoryDefinition(1, 'biz', 'Business Directory', 'business');
		$dir->setFacetsConfig(['fields' => ['category' => ['kind' => 'taxonomy']]]);
		$dir->setSortConfig(['default' => 'newest', 'options' => ['name' => 'Name']]);
		$dir->setDisplayConfig(['pageSize' => 20]);

		$svc = new DirectoryQueryService(
			$this->createStub(Connection::class),
			(new \ReflectionClass(DatabaseTableNameResolver::class))->newInstanceWithoutConstructor(),
			$this->createStub(CacheInterface::class),
			$this->createStub(DatabaseCacheManager::class),
			new PublishedContentContext(),
		);

		$normalized = $svc->normalizeParams($dir, [
			'q' => str_repeat('x', 200),
			'f' => ['category' => ['1', '2'], 'secret_field' => 'leaked'],
			'bbox' => '-75,40,-73,41',
			'sort' => 'sql_injection',
			'page' => 9999,
			'limit' => 500,
		]);

		self::assertSame(128, strlen($normalized['q']));
		self::assertSame(['category' => ['1', '2']], $normalized['filters']);
		self::assertSame([-75.0, 40.0, -73.0, 41.0], $normalized['bbox']);
		self::assertSame('newest', $normalized['sort']);
		self::assertSame(500, $normalized['page']);
		self::assertSame(100, $normalized['limit']);
	}

	public function testOsmLeafletMapProviderEnforcesHttpsAndZoomBounds(): void
	{
		$dir = new DirectoryDefinition(1, 'places', 'Places', 'place');
		$dir->setMapConfig(['tileUrl' => 'http://insecure.example/{z}/{x}/{y}.png', 'defaultZoom' => 99]);

		$provider = new OsmLeafletMapProvider();
		$cfg = $provider->getClientConfig($dir);

		self::assertSame('osm_leaflet', $provider->getKey());
		self::assertSame('osm_tiles', $provider->getConsentServiceKey());
		self::assertSame('https://tile.openstreetmap.org/{z}/{x}/{y}.png', $cfg['tileUrl']);
		self::assertSame(19, $cfg['defaultZoom']);
	}
}
