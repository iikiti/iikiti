<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Security;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ControlPlane\Transport\NonceReplayGuard;
use iikiti\CMS\ControlPlane\Transport\SignedEnvelopeCodec;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Runtime\RuntimeModeContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Stateless Ed25519 authenticator for `^/_cp/(runtime|control-plane)/` routes.
 * Checks path prefix before touching the database.
 */
final class ControlPlaneRequestAuthenticator extends AbstractAuthenticator
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly NonceReplayGuard $nonceGuard,
		private readonly RuntimeModeContext $runtimeMode,
		private readonly SignedEnvelopeCodec $envelopeCodec = new SignedEnvelopeCodec(),
	) {
	}

	public function supports(Request $request): bool
	{
		$path = $request->getPathInfo();
		if ('/_cp/control-plane/enroll' === $path || '/_cp/control-plane/sso/authorize' === $path) {
			return false;
		}

		return str_starts_with($path, '/_cp/runtime/') || str_starts_with($path, '/_cp/control-plane/');
	}

	public function authenticate(Request $request): SelfValidatingPassport
	{
		$headers = [
			SignedEnvelopeCodec::HEADER_SIGNATURE => $request->headers->get(SignedEnvelopeCodec::HEADER_SIGNATURE),
			SignedEnvelopeCodec::HEADER_TIMESTAMP => $request->headers->get(SignedEnvelopeCodec::HEADER_TIMESTAMP),
			SignedEnvelopeCodec::HEADER_NONCE => $request->headers->get(SignedEnvelopeCodec::HEADER_NONCE),
			SignedEnvelopeCodec::HEADER_SENDER_ID => $request->headers->get(SignedEnvelopeCodec::HEADER_SENDER_ID),
			SignedEnvelopeCodec::HEADER_AUDIENCE_ID => $request->headers->get(SignedEnvelopeCodec::HEADER_AUDIENCE_ID),
			SignedEnvelopeCodec::HEADER_KEY_ID => $request->headers->get(SignedEnvelopeCodec::HEADER_KEY_ID),
		];

		$senderId = $headers[SignedEnvelopeCodec::HEADER_SENDER_ID] ?? '';
		$nonce = $headers[SignedEnvelopeCodec::HEADER_NONCE] ?? '';
		$kid = $headers[SignedEnvelopeCodec::HEADER_KEY_ID] ?? '';

		if ('' === $senderId || '' === $nonce || '' === $kid) {
			throw new CustomUserMessageAuthenticationException('Missing required Control Plane signature headers.');
		}

		$path = $request->getPathInfo();
		$rawQuery = $request->getQueryString() ?? '';
		$body = $request->getContent();
		$method = strtoupper($request->getMethod());

		if (str_starts_with($path, '/_cp/runtime/')) {
			if (!$this->runtimeMode->isSiteRuntime()) {
				throw new CustomUserMessageAuthenticationException('Site Runtime endpoint is disabled on this deployment role.');
			}
			$principal = $this->verifyFromControlPlane($method, $path, $rawQuery, $body, $headers, $senderId, $kid, $nonce);
		} else {
			if (!$this->runtimeMode->isControlPlane()) {
				throw new CustomUserMessageAuthenticationException('Control Plane endpoint is disabled on this deployment role.');
			}
			$principal = $this->verifyFromSiteRuntime($method, $path, $rawQuery, $body, $headers, $senderId, $nonce);
		}

		return new SelfValidatingPassport(
			new UserBadge($principal->getUserIdentifier(), static fn (): ControlPlanePrincipal => $principal),
		);
	}

	public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
	{
		return null;
	}

	public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
	{
		return new JsonResponse(['error' => 'control_plane_auth_failed', 'message' => $exception->getMessageKey()], Response::HTTP_UNAUTHORIZED);
	}

	/**
	 * @param array<string, string|null> $headers
	 */
	private function verifyFromControlPlane(
		string $method,
		string $path,
		string $rawQuery,
		string $body,
		array $headers,
		string $senderId,
		string $kid,
		string $nonce,
	): ControlPlanePrincipal {
		$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
		$link = $this->connection->fetchAssociative(
			sprintf('SELECT control_plane_public_keys_json, runtime_uuid, site_uuid FROM %s WHERE id = 1', $linkTable),
		);
		if (!is_array($link)) {
			throw new CustomUserMessageAuthenticationException('Site Runtime is not enrolled with a Control Plane.');
		}

		$publicKeys = json_decode((string) ($link['control_plane_public_keys_json'] ?? '{}'), true);
		$publicKey = is_array($publicKeys) && is_string($publicKeys[$kid] ?? null) ? $publicKeys[$kid] : '';
		$runtimeUuid = (string) ($link['runtime_uuid'] ?? '');
		if ('' === $publicKey || '' === $runtimeUuid) {
			throw new CustomUserMessageAuthenticationException('Control Plane public key for the requested key ID is unavailable.');
		}

		if (!$this->envelopeCodec->verify($method, $path, $rawQuery, $body, $headers, $runtimeUuid, $publicKey)) {
			throw new CustomUserMessageAuthenticationException('Invalid Control Plane envelope signature.');
		}

		if (!$this->nonceGuard->consumeRequestNonce($senderId, $nonce)) {
			throw new CustomUserMessageAuthenticationException('Replayed Control Plane request nonce.');
		}

		return new ControlPlanePrincipal($senderId, 'control_plane', $runtimeUuid, (string) ($link['site_uuid'] ?? ''));
	}

	/**
	 * @param array<string, string|null> $headers
	 */
	private function verifyFromSiteRuntime(
		string $method,
		string $path,
		string $rawQuery,
		string $body,
		array $headers,
		string $senderId,
		string $nonce,
	): ControlPlanePrincipal {
		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');
		$runtime = $this->connection->fetchAssociative(
			sprintf(
				"SELECT runtime_uuid, site_uuid, ed25519_public_key, previous_ed25519_public_key, status FROM %s WHERE runtime_uuid = :uuid AND status IN ('active', 'pending', 'degraded', 'draining')",
				$runtimesTable,
			),
			['uuid' => $senderId],
		);
		if (!is_array($runtime)) {
			throw new CustomUserMessageAuthenticationException('Unknown or revoked Site Runtime.');
		}

		$candidates = [(string) ($runtime['ed25519_public_key'] ?? '')];
		if (is_string($runtime['previous_ed25519_public_key'] ?? null) && '' !== $runtime['previous_ed25519_public_key']) {
			$candidates[] = $runtime['previous_ed25519_public_key'];
		}

		$verified = false;
		foreach ($candidates as $publicKey) {
			if ('' !== $publicKey && $this->envelopeCodec->verify($method, $path, $rawQuery, $body, $headers, 'control_plane', $publicKey)) {
				$verified = true;
				break;
			}
		}

		if (!$verified) {
			throw new CustomUserMessageAuthenticationException('Invalid Site Runtime envelope signature.');
		}

		if (!$this->nonceGuard->consumeRequestNonce($senderId, $nonce)) {
			throw new CustomUserMessageAuthenticationException('Replayed Site Runtime request nonce.');
		}

		return new ControlPlanePrincipal($senderId, 'site_runtime', (string) $runtime['runtime_uuid'], (string) $runtime['site_uuid']);
	}
}
