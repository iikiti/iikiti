<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Fonts;

use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\Fonts\Controller\FontAssetController;
use iikiti\Extension\Fonts\Model\FontServedBinary;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class FontAssetControllerTest extends TestCase
{
	public function testServesWoff2WithImmutableSecurityHeadersAndHandles304(): void
	{
		$token = hash('sha256', 'font-token');
		$storageKey = substr($token, 0, 2).'/'.$token.'.woff2';
		$payload = 'wOF2'.str_repeat("\0", 44);

		$repo = $this->createStub(FontFamilyRepository::class);
		$repo->method('findBinaryByTokenForSite')->willReturn(
			new FontServedBinary($token, $storageKey, strlen($payload), 1, 'Inter', 'v1', 'full'),
		);

		$storage = $this->createStub(AssetStorageInterface::class);
		$storage->method('exists')->willReturn(true);
		$storage->method('readStream')->willReturnCallback(static function () use ($payload) {
			$stream = fopen('php://temp', 'w+b');
			assert(false !== $stream);
			fwrite($stream, $payload);
			rewind($stream);

			return $stream;
		});

		$controller = new FontAssetController($repo, $storage, 'all', null, null);
		$response = $controller->serve(Request::create('/plugin-assets/iikiti-fonts/f/'.$token.'.woff2'), $token);

		self::assertInstanceOf(StreamedResponse::class, $response);
		self::assertSame(Response::HTTP_OK, $response->getStatusCode());
		self::assertSame('font/woff2', $response->headers->get('Content-Type'));
		self::assertStringContainsString('immutable', (string) $response->headers->get('Cache-Control'));
		self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
		self::assertSame('same-origin', $response->headers->get('Cross-Origin-Resource-Policy'));
		self::assertSame('"'.$token.'"', $response->getEtag());

		$notModifiedReq = Request::create('/plugin-assets/iikiti-fonts/f/'.$token.'.woff2');
		$notModifiedReq->headers->set('If-None-Match', '"'.$token.'"');
		$notModifiedResp = $controller->serve($notModifiedReq, $token);
		self::assertSame(Response::HTTP_NOT_MODIFIED, $notModifiedResp->getStatusCode());
	}

	public function testFailsClosedOnInactivePluginOrMissingToken(): void
	{
		$token = hash('sha256', 'missing');
		$repo = $this->createStub(FontFamilyRepository::class);
		$repo->method('findBinaryByTokenForSite')->willReturn(null);
		$storage = $this->createStub(AssetStorageInterface::class);
		$controller = new FontAssetController($repo, $storage, 'all', null, null);

		$this->expectException(NotFoundHttpException::class);
		$controller->serve(Request::create('/plugin-assets/iikiti-fonts/f/'.$token.'.woff2'), $token);
	}
}
