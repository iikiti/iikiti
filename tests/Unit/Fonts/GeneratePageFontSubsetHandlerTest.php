<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Fonts;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\Fonts\Entity\FontFamily;
use iikiti\Extension\Fonts\Message\GeneratePageFontSubsetMessage;
use iikiti\Extension\Fonts\MessageHandler\GeneratePageFontSubsetHandler;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;
use iikiti\Extension\Fonts\Service\PageGlyphSubsetter;
use iikiti\Extension\Fonts\Service\Woff2Subsetter;
use PHPUnit\Framework\TestCase;

final class GeneratePageFontSubsetHandlerTest extends TestCase
{
	public function testRejectsTamperedTokenAndOutOfRangeCodepoints(): void
	{
		$repo = $this->createMock(FontFamilyRepository::class);
		$repo->expects(self::never())->method('find');

		$storage = $this->createStub(AssetStorageInterface::class);
		$handler = new GeneratePageFontSubsetHandler(
			$repo,
			$this->createStub(EntityManagerInterface::class),
			$storage,
			new Woff2Subsetter($storage, pyftsubsetBin: ''),
		);

		$variantSha = hash('sha256', 'v');
		// Invalid control character codepoint (< 0x20)
		$handler(new GeneratePageFontSubsetMessage(
			siteId: 1,
			familyId: 1,
			variantId: 'v1',
			variantSha256: $variantSha,
			token: hash('sha256', 'bad'),
			codepointsHash: hash('sha256', '10'),
			codepoints: [0x0A],
		));
	}

	public function testRejectsCrossSiteMessageForSiteScopedFamily(): void
	{
		$variantSha = hash('sha256', 'v');
		$cps = [0x20, 0x41];
		['token' => $token, 'codepointsHash' => $cpHash] = PageGlyphSubsetter::computeToken(2, $variantSha, $cps);

		$family = new FontFamily();
		$family->setScopeType(FontFamily::SCOPE_SITE);
		$family->setScopeId(1);
		$family->setSubsetMode(FontFamily::SUBSET_PAGE_EXACT);
		$family->setActive(true);

		$repo = $this->createStub(FontFamilyRepository::class);
		$repo->method('find')->willReturn($family);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::never())->method('flush');

		$storage = $this->createStub(AssetStorageInterface::class);
		$handler = new GeneratePageFontSubsetHandler($repo, $em, $storage, new Woff2Subsetter($storage, pyftsubsetBin: ''));
		$handler(new GeneratePageFontSubsetMessage(2, 1, 'v1', $variantSha, $token, $cpHash, $cps));
	}
}
