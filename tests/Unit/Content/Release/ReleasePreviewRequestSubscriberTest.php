<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\Release;

use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemAdapterRegistry;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewContext;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewRequestSubscriber;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewSigner;
use iikiti\CMS\Repository\Content\ContentReleaseItemRepository;
use iikiti\CMS\Repository\Content\ContentReleasePreviewLinkRepository;
use iikiti\CMS\Repository\Object\ContentReleaseRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ReleasePreviewRequestSubscriberTest extends TestCase
{
	public function testSkipsNonLiveRoutesWithZeroDbCalls(): void
	{
		$pubCtx = new PublishedContentContext();
		$pubCtx->setUnfiltered(); // e.g., /admin or ?edit
		$previewCtx = new ReleasePreviewContext();
		$signer = new ReleasePreviewSigner('test-secret', 'fallback');

		$links = $this->createMock(ContentReleasePreviewLinkRepository::class);
		$links->expects(self::never())->method('findByTokenId');

		$subscriber = new ReleasePreviewRequestSubscriber(
			$pubCtx,
			$previewCtx,
			$signer,
			$links,
			$this->createStub(ContentReleaseRepository::class),
			$this->createStub(ContentReleaseItemRepository::class),
			new ReleaseItemAdapterRegistry([]),
		);

		$request = Request::create('/admin/pages', 'GET', [], [ReleasePreviewSigner::COOKIE_NAME => 'anything']);
		$event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

		$subscriber->onKernelRequest($event);
		self::assertFalse($previewCtx->isActive());
		self::assertNull($request->attributes->get('_iikiti_clear_release_preview_cookie'));
	}

	public function testBogusHeaderDoesNotSetClearCookieAttribute(): void
	{
		$pubCtx = new PublishedContentContext();
		$pubCtx->setLive();
		$previewCtx = new ReleasePreviewContext();
		$signer = new ReleasePreviewSigner('test-secret', 'fallback');

		$subscriber = new ReleasePreviewRequestSubscriber(
			$pubCtx,
			$previewCtx,
			$signer,
			$this->createStub(ContentReleasePreviewLinkRepository::class),
			$this->createStub(ContentReleaseRepository::class),
			$this->createStub(ContentReleaseItemRepository::class),
			new ReleaseItemAdapterRegistry([]),
		);

		$request = Request::create('/landing', 'GET');
		$request->headers->set(ReleasePreviewSigner::SPLIT_HEADER_NAME, 'bogus.header.value');
		$event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

		$subscriber->onKernelRequest($event);
		self::assertFalse($previewCtx->isActive());
		self::assertNull($request->attributes->get('_iikiti_clear_release_preview_cookie'));
	}
}
