<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache\Edge;

use iikiti\CMS\Cache\Edge\CacheTagInvalidationResolver;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use PHPUnit\Framework\TestCase;

final class CacheTagInvalidationResolverTest extends TestCase
{
	public function testMapsEntitiesAndAppliesDenylist(): void
	{
		$resolver = new CacheTagInvalidationResolver(new CacheTag(''));

		$page = $this->withId(new Page(), '10', '2');
		$template = $this->withId(new Template(), '20', '2');
		$token = $this->withId(new ApiToken(), '30', '0');
		$user = $this->withId(new User(), '40', '2');
		$site = $this->withId(new Site(), '2', '0');

		// Listing-relevant update on page adds obj + list tags; ApiToken emits nothing; User emits only obj_40.
		$result = $resolver->resolve(
			inserted: [],
			updated: [$page, $template, $token, $user, $site],
			deleted: [],
			changeSets: [
				spl_object_id($page) => ['title' => ['Old', 'New']],
				spl_object_id($template) => ['blocks' => [[], []]],
				spl_object_id($token) => ['token' => ['a', 'b']],
				spl_object_id($user) => ['email' => ['a', 'b']],
				spl_object_id($site) => ['configuration' => [[], []]],
			],
		);

		self::assertFalse($result['fallbackGlobal']);
		self::assertArrayHasKey(2, $result['tagsBySite']);
		self::assertContains('obj_10', $result['tagsBySite'][2]);
		self::assertContains('list_2_page', $result['tagsBySite'][2]);
		self::assertContains('list_2_objects', $result['tagsBySite'][2]);
		self::assertContains('obj_20', $result['tagsBySite'][2]);
		self::assertContains('obj_40', $result['tagsBySite'][2]);
		self::assertContains('site_2', $result['tagsBySite'][2]);
		self::assertNotContains('obj_30', $result['tagsBySite'][2]);
		self::assertArrayNotHasKey(0, $result['tagsBySite']);
	}

	/**
	 * @template T of \iikiti\CMS\Entity\DbObject
	 *
	 * @param T $entity
	 *
	 * @return T
	 */
	private function withId(\iikiti\CMS\Entity\DbObject $entity, string $id, string $siteId): \iikiti\CMS\Entity\DbObject
	{
		$ref = new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id');
		$ref->setValue($entity, $id);
		$entity->setSiteId($siteId);

		return $entity;
	}
}
