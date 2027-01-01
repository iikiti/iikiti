<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Service;

use iikiti\Extension\SsoOidc\Dto\SsoAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Repository\SsoReplayAssertionRepository;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Settings;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * SAML 2.0 SP-initiated authentication engine backed by `onelogin/php-saml`.
 *
 * Stores pending `AuthnRequest` IDs in `cache.app` (instead of PHP session)
 * so cross-site IdP HTTP-POST callbacks to ACS work under `SameSite=Lax`/`Strict`.
 */
class SamlClientService
{
	private const int REQUEST_TTL_SECONDS = 600;
	private const string CACHE_PREFIX = 'iikiti_sso_saml_req_';
	private const string SAML_NS = 'urn:oasis:names:tc:SAML:2.0:assertion';

	public function __construct(
		private readonly CacheItemPoolInterface $cache,
		private readonly SsoSecretStore $secrets,
		private readonly SsoUrlValidator $urlValidator,
		private readonly SsoReplayAssertionRepository $replayAssertions,
	) {
	}

	public const string COOKIE_HTTPS = '__Host-iikiti_saml_nonce';
	public const string COOKIE_DEV = 'iikiti_saml_nonce';

	public function buildLoginRedirectUrl(
		SsoProvider $provider,
		string $acsUrl,
		string $metadataUrl,
		?string $relayState = null,
		bool $forceAuthn = false,
		?string $correlationNonce = null,
	): string {
		$spPrivateKey = $this->loadSpPrivateKeyIfNeeded($provider, true);
		try {
			$auth = new Auth($this->buildSettings($provider, $acsUrl, $metadataUrl, $spPrivateKey));
			$url = $auth->login($relayState ?? '/', [], $forceAuthn, false, true);
			$requestId = $auth->getLastRequestID();
			if ('' === $url || '' === $requestId) {
				throw new \RuntimeException('Failed to construct SAML AuthnRequest.');
			}

			$item = $this->cache->getItem(self::CACHE_PREFIX.hash('sha256', $requestId));
			$item->set([
				'request_id' => $requestId,
				'provider_id' => $provider->getId(),
				'relay_state' => $relayState,
				'force_authn' => $forceAuthn,
				'reauth_requested_at' => $forceAuthn ? time() : null,
				'nonce_hash' => null !== $correlationNonce && '' !== $correlationNonce ? hash('sha256', $correlationNonce) : null,
				'expires_at' => time() + self::REQUEST_TTL_SECONDS,
			]);
			$item->expiresAfter(self::REQUEST_TTL_SECONDS);
			$this->cache->save($item);

			return $url;
		} finally {
			if ('' !== $spPrivateKey) {
				sodium_memzero($spPrivateKey);
			}
		}
	}

	public function handleAcs(SsoProvider $provider, Request $request, string $acsUrl, string $metadataUrl): SsoAssertion
	{
		$rawResponse = $request->request->get('SAMLResponse');
		$decodedXml = \is_string($rawResponse) ? base64_decode($rawResponse, true) : false;
		$inResponseTo = \is_string($decodedXml) ? $this->extractInResponseTo($decodedXml) : null;
		if (null === $inResponseTo || '' === $inResponseTo) {
			throw new \InvalidArgumentException('Unsolicited SAML responses without InResponseTo are rejected.');
		}

		$cacheKey = self::CACHE_PREFIX.hash('sha256', $inResponseTo);
		$item = $this->cache->getItem($cacheKey);
		$pending = $item->isHit() ? $item->get() : null;
		$this->cache->deleteItem($cacheKey);

		if (!\is_array($pending) ||
			($pending['expires_at'] ?? 0) < time() ||
			($pending['provider_id'] ?? null) !== $provider->getId()) {
			throw new \InvalidArgumentException('SAML InResponseTo does not match an active AuthnRequest.');
		}

		$expectedNonceHash = $pending['nonce_hash'] ?? null;
		if (\is_string($expectedNonceHash) && '' !== $expectedNonceHash) {
			$cookieName = $request->isSecure() ? self::COOKIE_HTTPS : self::COOKIE_DEV;
			$cookieValue = $request->cookies->get($cookieName);
			if (!\is_string($cookieValue) || '' === $cookieValue || !hash_equals($expectedNonceHash, hash('sha256', $cookieValue))) {
				throw new \InvalidArgumentException('SAML login correlation cookie is missing or invalid.');
			}
		}

		$spPrivateKey = $this->loadSpPrivateKeyIfNeeded($provider, false);
		try {
			$auth = new Auth($this->buildSettings($provider, $acsUrl, $metadataUrl, $spPrivateKey));
			// Pass the verified pending $inResponseTo so onelogin/php-saml validates
			// both <samlp:Response InResponseTo> and signed <saml:SubjectConfirmationData InResponseTo>.
			$auth->processResponse($inResponseTo);

			$errors = $auth->getErrors();
			if ([] !== $errors || !$auth->isAuthenticated()) {
				$reason = $auth->getLastErrorReason() ?? implode(', ', $errors);
				throw new \InvalidArgumentException(sprintf('SAML ACS validation failed: %s', $reason));
			}

			$assertionId = $auth->getLastAssertionId();
			$providerId = $provider->getId();
			if ('' !== $assertionId && null !== $providerId) {
				$notOnOrAfter = $auth->getLastAssertionNotOnOrAfter();
				$expiresAt = \DateTimeImmutable::createFromTimestamp($notOnOrAfter > 0 ? $notOnOrAfter : time() + 3600);
				if (!$this->replayAssertions->recordIfFresh($providerId, $assertionId, $expiresAt)) {
					throw new \InvalidArgumentException('SAML assertion replay detected.');
				}
			}

			$config = $provider->getConfig();
			$attributes = $auth->getAttributes();
			$subject = $auth->getNameId();
			if ('' === $subject) {
				throw new \InvalidArgumentException('SAML assertion is missing NameID.');
			}

			$emailAttr = (string) ($config['emailAttribute'] ?? 'email');
			$usernameAttr = (string) ($config['usernameAttribute'] ?? 'username');
			$groupsAttr = (string) ($config['groupsAttribute'] ?? 'groups');

			$email = $this->firstAttributeString($attributes, $emailAttr);
			$username = $this->firstAttributeString($attributes, $usernameAttr);
			$groups = $this->attributeStringList($attributes, $groupsAttr);

			$trustedMfa = $provider->getTrustedIdpMfaValues();

			$xml = $auth->getLastResponseXML() ?? '';
			$authTime = self::extractAssertionAuthnInstant($xml);
			$reauthRequestedAt = $pending['reauth_requested_at'] ?? null;
			if (\is_int($reauthRequestedAt) && (null === $authTime || $authTime < ($reauthRequestedAt - 60))) {
				throw new \InvalidArgumentException('SAML assertion AuthnInstant is stale for forced re-authentication.');
			}

			$authnContexts = self::extractAssertionAuthnContextClassRefs($xml);
			$idpAssertedMfa = false;
			if ([] !== $trustedMfa) {
				foreach ($authnContexts as $ctx) {
					if (\in_array($ctx, $trustedMfa, true)) {
						$idpAssertedMfa = true;
						break;
					}
				}
			}

			return new SsoAssertion(
				subject: $subject,
				email: $email,
				emailVerified: true,
				username: $username,
				groups: $groups,
				idpAssertedMfa: $idpAssertedMfa,
				authTime: $authTime,
			);
		} finally {
			if ('' !== $spPrivateKey) {
				sodium_memzero($spPrivateKey);
			}
		}
	}

	public function buildSpMetadataXml(SsoProvider $provider, string $acsUrl, string $metadataUrl): string
	{
		// Never load SP private key for public metadata generation.
		$settings = new Settings($this->buildSettings($provider, $acsUrl, $metadataUrl, ''), true);

		return $settings->getSPMetadata();
	}

	/**
	 * Extracts `<saml:AuthnContextClassRef>` values strictly from `<saml:Assertion>`
	 * elements (never from raw XML comments, unsigned wrappers, or attributes).
	 *
	 * @return list<string>
	 */
	public static function extractAssertionAuthnContextClassRefs(string $xml): array
	{
		if ('' === trim($xml)) {
			return [];
		}
		$dom = new \DOMDocument();
		if (false === @$dom->loadXML($xml, LIBXML_NONET)) {
			return [];
		}
		$xpath = new \DOMXPath($dom);
		$xpath->registerNamespace('saml', self::SAML_NS);
		$nodes = $xpath->query('//saml:Assertion/saml:AuthnStatement/saml:AuthnContext/saml:AuthnContextClassRef');
		if (false === $nodes) {
			return [];
		}

		$refs = [];
		foreach ($nodes as $node) {
			if (!$node instanceof \DOMNode) {
				continue;
			}
			$text = trim($node->textContent);
			if ('' !== $text) {
				$refs[] = $text;
			}
		}

		return array_values(array_unique($refs));
	}

	/**
	 * Extracts the `AuthnInstant` attribute from the verified `<saml:Assertion>/<saml:AuthnStatement>`
	 * as a UTC UNIX timestamp.
	 */
	public static function extractAssertionAuthnInstant(string $xml): ?int
	{
		if ('' === trim($xml)) {
			return null;
		}
		$dom = new \DOMDocument();
		if (false === @$dom->loadXML($xml, LIBXML_NONET)) {
			return null;
		}
		$xpath = new \DOMXPath($dom);
		$xpath->registerNamespace('saml', self::SAML_NS);
		$nodes = $xpath->query('//saml:Assertion/saml:AuthnStatement/@AuthnInstant');
		if (false === $nodes || 0 === $nodes->length) {
			return null;
		}
		$raw = trim((string) $nodes->item(0)?->nodeValue);
		if ('' === $raw) {
			return null;
		}
		try {
			return new \DateTimeImmutable($raw, new \DateTimeZone('UTC'))->getTimestamp();
		} catch (\Throwable) {
			return null;
		}
	}

	private function loadSpPrivateKeyIfNeeded(SsoProvider $provider, bool $isAuthnRequest): string
	{
		$config = $provider->getConfig();
		$needed = $isAuthnRequest ?
			(bool) ($config['authnRequestsSigned'] ?? false) :
			(bool) ($config['wantAssertionsEncrypted'] ?? false);

		return $needed ? ($this->secrets->getSpPrivateKey($provider) ?? '') : '';
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildSettings(SsoProvider $provider, string $acsUrl, string $metadataUrl, #[\SensitiveParameter] string $spPrivateKey): array
	{
		$config = $provider->getConfig();
		$idpSsoUrl = (string) ($config['idpSsoUrl'] ?? '');
		if ('' !== $idpSsoUrl) {
			$idpSsoUrl = $this->urlValidator->assertSafeUrl($idpSsoUrl);
		}
		$idpSloUrl = \is_string($config['idpSloUrl'] ?? null) ? $config['idpSloUrl'] : '';
		if ('' !== $idpSloUrl) {
			$idpSloUrl = $this->urlValidator->assertSafeUrl($idpSloUrl);
		}

		$certs = $config['idpX509Certs'] ?? [];
		$certList = \is_array($certs) ?
			array_values(array_filter($certs, static fn (mixed $c): bool => \is_string($c) && '' !== trim($c))) :
			[];
		if ([] === $certList) {
			throw new \InvalidArgumentException('SAML provider must configure at least one IdP X.509 signing certificate.');
		}

		$spCert = (string) ($config['spX509Cert'] ?? '');

		$idp = [
			'entityId' => (string) ($config['idpEntityId'] ?? ''),
			'singleSignOnService' => [
				'url' => $idpSsoUrl,
			],
		];
		if ('' !== $idpSloUrl) {
			$idp['singleLogoutService'] = ['url' => $idpSloUrl];
		}
		if (\count($certList) > 1) {
			$idp['x509certMulti'] = ['signing' => $certList];
		} else {
			$idp['x509cert'] = $certList[0];
		}

		return [
			'strict' => true,
			'debug' => false,
			'sp' => [
				'entityId' => (string) ($config['spEntityId'] ?? $metadataUrl),
				'assertionConsumerService' => [
					'url' => $acsUrl,
				],
				'NameIDFormat' => (string) ($config['nameIdFormat'] ?? 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress'),
				'x509cert' => $spCert,
				'privateKey' => $spPrivateKey,
			],
			'idp' => $idp,
			'security' => [
				'authnRequestsSigned' => (bool) ($config['authnRequestsSigned'] ?? false),
				// Always require signed assertions to prevent unsigned SAML injection.
				'wantAssertionsSigned' => true,
				'wantAssertionsEncrypted' => (bool) ($config['wantAssertionsEncrypted'] ?? false),
				'wantXMLValidation' => true,
				'lowercaseUrlencoding' => true,
				'rejectUnsolicitedResponsesWithInResponseTo' => true,
			],
		];
	}

	private function extractInResponseTo(string $xml): ?string
	{
		if ('' === trim($xml)) {
			return null;
		}
		$dom = new \DOMDocument();
		if (false === @$dom->loadXML($xml, LIBXML_NONET)) {
			return null;
		}
		$attr = $dom->documentElement?->getAttribute('InResponseTo');

		return \is_string($attr) && '' !== trim($attr) ? trim($attr) : null;
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	private function firstAttributeString(array $attributes, string $key): ?string
	{
		$val = $attributes[$key] ?? null;
		if (\is_array($val) && \is_string($val[0] ?? null) && '' !== trim($val[0])) {
			return trim($val[0]);
		}

		return \is_string($val) && '' !== trim($val) ? trim($val) : null;
	}

	/**
	 * @param array<string, mixed> $attributes
	 *
	 * @return list<string>
	 */
	private function attributeStringList(array $attributes, string $key): array
	{
		$val = $attributes[$key] ?? [];
		if (!\is_array($val)) {
			return \is_string($val) && '' !== trim($val) ? [trim($val)] : [];
		}

		$out = [];
		foreach ($val as $item) {
			if (\is_string($item) && '' !== trim($item)) {
				$out[] = trim($item);
			}
		}

		return array_values(array_unique($out));
	}
}
