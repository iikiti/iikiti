<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Entity\CommMessageEvent;
use iikiti\Extension\Communications\Service\TokenSigner;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class TrackingController
{
	/** 1x1 transparent GIF */
	private const string TRANSPARENT_GIF = "\x47\x49\x46\x38\x39\x61\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff\x21\xf9\x04\x01\x00\x00\x00\x00\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00\x3b";

	public function __construct(
		private TokenSigner $tokenSigner,
		private EntityManagerInterface $entityManager,
	) {
	}

	#[Route('/communications/t/c/{token}', name: 'communications_track_click', methods: ['GET'])]
	public function click(string $token): Response
	{
		$claims = $this->tokenSigner->verify('click', $token);
		if (null === $claims || !is_int($claims['mid'] ?? null) || !is_int($claims['idx'] ?? null)) {
			return new Response('Not found', Response::HTTP_NOT_FOUND);
		}

		$message = $this->entityManager->find(CommMessage::class, $claims['mid']);
		if (!$message instanceof CommMessage) {
			return new Response('Not found', Response::HTTP_NOT_FOUND);
		}

		$links = $message->getLinks() ?? [];
		$destination = $links[$claims['idx']] ?? null;
		if (!is_string($destination) || null === UriHelper::parseAbsoluteAuthorityUrl($destination)) {
			return new Response('Not found', Response::HTTP_NOT_FOUND);
		}

		$this->entityManager->persist(new CommMessageEvent(
			type: 'click',
			siteId: $message->getSiteId(),
			messageId: $message->getId(),
			transportId: $message->getTransportId(),
			meta: ['idx' => $claims['idx']],
		));
		$this->entityManager->flush();

		return new RedirectResponse($destination, Response::HTTP_FOUND, ['Cache-Control' => 'no-store']);
	}

	#[Route('/communications/t/o/{token}', name: 'communications_track_open', methods: ['GET'])]
	public function open(string $token): Response
	{
		$claims = $this->tokenSigner->verify('open', $token);
		if (null !== $claims && is_int($claims['mid'] ?? null)) {
			$message = $this->entityManager->find(CommMessage::class, $claims['mid']);
			if ($message instanceof CommMessage) {
				$this->entityManager->persist(new CommMessageEvent(
					type: 'open',
					siteId: $message->getSiteId(),
					messageId: $message->getId(),
					transportId: $message->getTransportId(),
				));
				$this->entityManager->flush();
			}
		}

		return new Response(self::TRANSPARENT_GIF, Response::HTTP_OK, [
			'Content-Type' => 'image/gif',
			'Cache-Control' => 'no-store, no-cache, must-revalidate',
		]);
	}
}
