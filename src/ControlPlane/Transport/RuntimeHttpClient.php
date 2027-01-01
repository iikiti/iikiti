<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Transport;

use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * SSRF-hardened, Ed25519-signed HTTP client for Control Plane <-> Remote Site
 * Runtime communication.
 */
final readonly class RuntimeHttpClient
{
	private HttpClientInterface $client;

	public function __construct(
		HttpClientInterface $httpClient,
		private RuntimeModeContext $runtimeMode,
		private SignedEnvelopeCodec $envelopeCodec = new SignedEnvelopeCodec(),
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
		private ?ProfilerTimer $timer = null,
	) {
		$this->client = ($httpClient instanceof MockHttpClient || $runtimeMode->allowsPrivateNetwork()) ?
			$httpClient :
			new NoPrivateNetworkHttpClient($httpClient);
	}

	/**
	 * Signs with {@see ControlPlaneSigningKeyring} without exposing raw secret
	 * key bytes to callers.
	 *
	 * @param array<string, mixed>|null $jsonBody
	 *
	 * @return array{status: int, body: string, json: array<string, mixed>|null}
	 */
	public function sendSignedWithKeyring(
		string $method,
		string $absoluteUrl,
		string $senderId,
		string $audienceId,
		ControlPlaneSigningKeyring $keyring,
		?array $jsonBody = null,
		bool $enforceAllowList = true,
	): array {
		$parts = $this->validateTarget($absoluteUrl, $enforceAllowList);
		$body = null !== $jsonBody ? json_encode($jsonBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : '';
		$timestamp = time();
		$nonce = bin2hex(random_bytes(16));
		$kid = $keyring->getActiveKeyId();
		$canonical = $this->envelopeCodec->buildCanonicalString(
			$method,
			$parts['path'],
			$parts['query'],
			$body,
			$timestamp,
			$nonce,
			$senderId,
			$audienceId,
			$kid,
		);
		$signed = $keyring->sign($canonical);

		$headers = [
			SignedEnvelopeCodec::HEADER_SIGNATURE => $signed['signature'],
			SignedEnvelopeCodec::HEADER_TIMESTAMP => (string) $timestamp,
			SignedEnvelopeCodec::HEADER_NONCE => $nonce,
			SignedEnvelopeCodec::HEADER_SENDER_ID => $senderId,
			SignedEnvelopeCodec::HEADER_AUDIENCE_ID => $audienceId,
			SignedEnvelopeCodec::HEADER_KEY_ID => $signed['kid'],
		];
		if (null !== $jsonBody) {
			$headers['Content-Type'] = 'application/json';
		}

		return $this->dispatch($method, $absoluteUrl, $headers, $body);
	}

	/**
	 * @param array<string, mixed>|null $jsonBody
	 *
	 * @return array{status: int, body: string, json: array<string, mixed>|null}
	 */
	public function sendSigned(
		string $method,
		string $absoluteUrl,
		string $senderId,
		string $audienceId,
		string $kid,
		#[\SensitiveParameter]
		string $ed25519SecretKeyBase64,
		?array $jsonBody = null,
		bool $enforceAllowList = true,
	): array {
		$parts = $this->validateTarget($absoluteUrl, $enforceAllowList);
		$body = null !== $jsonBody ? json_encode($jsonBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : '';

		$headers = $this->envelopeCodec->signHeaders(
			$method,
			$parts['path'],
			$parts['query'],
			$body,
			$senderId,
			$audienceId,
			$kid,
			$ed25519SecretKeyBase64,
		);
		if (null !== $jsonBody) {
			$headers['Content-Type'] = 'application/json';
		}

		return $this->dispatch($method, $absoluteUrl, $headers, $body);
	}

	/**
	 * @return array{path: string, query: string}
	 */
	private function validateTarget(string $absoluteUrl, bool $enforceAllowList): array
	{
		$isProd = 'prod' === strtolower($this->environment);
		$allowedSchemes = $isProd ? ['https'] : ['http', 'https'];
		$parsedUrl = UriHelper::parseAbsoluteAuthorityUrl($absoluteUrl, $allowedSchemes);
		if (null === $parsedUrl) {
			throw new \InvalidArgumentException(sprintf('Invalid runtime URL "%s" (HTTPS required in prod).', $absoluteUrl));
		}
		$host = strtolower($parsedUrl->getAsciiHost() ?? '');
		if ('' === $host) {
			throw new \InvalidArgumentException('Runtime URL must contain a valid host.');
		}

		// Even when private RFC1918/VPC networks are allowed, unconditionally
		// block link-local, cloud metadata, and unspecified IP literals.
		if ($this->isForbiddenMetadataOrUnspecifiedHost($host)) {
			throw new \InvalidArgumentException(sprintf('Runtime host "%s" is unconditionally blocked (link-local/metadata/unspecified).', $host));
		}

		if ($enforceAllowList) {
			$allowedHosts = $this->runtimeMode->getAllowedRuntimeHosts();
			if ([] === $allowedHosts) {
				if ($isProd || $this->runtimeMode->isControlPlane()) {
					throw new \InvalidArgumentException('CONTROL_PLANE_ALLOWED_RUNTIME_HOSTS must be configured before contacting runtimes.');
				}
			} elseif (!in_array($host, $allowedHosts, true)) {
				throw new \InvalidArgumentException(sprintf('Runtime host "%s" is not in CONTROL_PLANE_ALLOWED_RUNTIME_HOSTS.', $host));
			}
		}

		$path = $parsedUrl->getPath();
		if ('' === $path) {
			$path = '/';
		}

		return [
			'path' => $path,
			'query' => $parsedUrl->getQuery() ?? '',
		];
	}

	private function isForbiddenMetadataOrUnspecifiedHost(string $host): bool
	{
		$bare = trim($host, '[]');
		if ('metadata.google.internal' === $bare || 'metadata' === $bare) {
			return true;
		}
		if (false === filter_var($bare, FILTER_VALIDATE_IP)) {
			return false;
		}
		if (str_starts_with($bare, '169.254.') || str_starts_with($bare, '0.') || '::' === $bare || '0:0:0:0:0:0:0:0' === $bare) {
			return true;
		}

		return 1 === preg_match('/^fe[89ab][0-9a-f]?:/i', $bare);
	}

	/**
	 * @param array<string, string> $headers
	 *
	 * @return array{status: int, body: string, json: array<string, mixed>|null}
	 */
	private function dispatch(string $method, string $absoluteUrl, array $headers, string $body): array
	{
		$execute = function () use ($method, $absoluteUrl, $headers, $body): ResponseInterface {
			return $this->client->request(strtoupper($method), $absoluteUrl, [
				'headers' => $headers,
				'body' => $body,
				'max_redirects' => 0,
				'timeout' => 5.0,
				'max_duration' => 15.0,
			]);
		};

		$response = null !== $this->timer ?
			$this->timer->measure('iikiti.control_plane.http_request', $execute, 'iikiti.control_plane') :
			$execute();

		$status = $response->getStatusCode();
		$rawBody = $response->getContent(false);
		$decoded = null;
		if ('' !== $rawBody) {
			try {
				$maybeJson = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
				if (is_array($maybeJson)) {
					$decoded = $maybeJson;
				}
			} catch (\JsonException) {
				$decoded = null;
			}
		}

		return ['status' => $status, 'body' => $rawBody, 'json' => $decoded];
	}
}
