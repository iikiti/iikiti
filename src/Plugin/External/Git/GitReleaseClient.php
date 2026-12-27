<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Git;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\External\Model\ExternalAuthType;
use iikiti\CMS\Plugin\External\Model\ExternalGitHostType;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Queries Git host releases APIs (GitHub, GitLab, Gitea/Forgejo) using
 * {@see NoPrivateNetworkHttpClient} with bounded timeouts and no redirects.
 */
final readonly class GitReleaseClient
{
	private const MAX_RELEASE_NOTES_LENGTH = 4000;

	public function __construct(
		private HttpClientInterface $httpClient,
		#[Autowire('%iikiti.plugin.git_timeout%')]
		private int $timeoutSeconds = 60,
		private bool $allowPrivateNetwork = false,
	) {
	}

	public static function supportsReleases(ExternalGitHostType $hostType): bool
	{
		return in_array($hostType, [ExternalGitHostType::GitHub, ExternalGitHostType::GitLab, ExternalGitHostType::Gitea], true);
	}

	/**
	 * @return list<array{ref: string, version: ?string, releaseNotes: ?string}>
	 *
	 * @throws PluginException
	 */
	public function fetchReleases(
		ExternalGitHostType $hostType,
		string $scheme,
		string $host,
		?int $port,
		string $repoPath,
		bool $allowPrerelease,
		?ExternalSourceCredentials $credentials,
	): array {
		if (!self::supportsReleases($hostType)) {
			throw new PluginException(sprintf('Host type "%s" does not support release API tracking. Use "tag" or "branch" mode instead.', $hostType->value));
		}

		$apiScheme = 'ssh' === $scheme ? 'https' : $scheme;
		$portSuffix = (null !== $port && 'ssh' !== $scheme) ? ':'.$port : '';
		$headers = ['Accept' => 'application/json'];

		$encodedPath = implode('/', array_map('rawurlencode', explode('/', trim($repoPath, '/'))));
		$token = (null !== $credentials && ExternalAuthType::HttpsToken === $credentials->authType) ? $credentials->token : null;
		switch ($hostType) {
			case ExternalGitHostType::GitHub:
				$apiHost = 'github.com' === $host ? 'api.github.com' : $host;
				$prefix = 'github.com' === $host ? '' : '/api/v3';
				$url = sprintf('%s://%s%s%s/repos/%s/releases?per_page=50', $apiScheme, $apiHost, $portSuffix, $prefix, $encodedPath);
				$headers['Accept'] = 'application/vnd.github+json';
				$headers['User-Agent'] = 'iikiti-cms-external-plugin-client';
				if (null !== $token && '' !== $token) {
					$headers['Authorization'] = 'Bearer '.$token;
				}
				break;

			case ExternalGitHostType::GitLab:
				$url = sprintf('%s://%s%s/api/v4/projects/%s/releases?per_page=50', $apiScheme, $host, $portSuffix, rawurlencode($repoPath));
				if (null !== $token && '' !== $token) {
					$headers['PRIVATE-TOKEN'] = $token;
				}
				break;

			case ExternalGitHostType::Gitea:
				$url = sprintf('%s://%s%s/api/v1/repos/%s/releases?limit=50', $apiScheme, $host, $portSuffix, $encodedPath);
				if (null !== $token && '' !== $token) {
					$headers['Authorization'] = 'token '.$token;
				}
				break;

			default:
				throw new PluginException('Unsupported Git host for release API.');
		}

		$client = ($this->allowPrivateNetwork || $this->httpClient instanceof MockHttpClient) ?
			$this->httpClient :
			new NoPrivateNetworkHttpClient($this->httpClient);

		try {
			$response = $client->request('GET', $url, [
				'timeout' => $this->timeoutSeconds,
				'max_redirects' => 0,
				'headers' => $headers,
			]);
			$status = $response->getStatusCode();
			if ($status < 200 || $status >= 300) {
				throw new PluginException(sprintf('Git releases API returned HTTP %d.', $status));
			}
			$items = $response->toArray(false);
		} catch (PluginException $exception) {
			throw $exception;
		} catch (\Throwable $exception) {
			$message = $exception->getMessage();
			if (null !== $credentials) {
				$message = $credentials->scrub($message);
			}
			// Do not attach the raw transport exception as $previous to prevent token leakage in logs/traces.
			throw new PluginException(sprintf('Could not fetch releases from Git host: %s', $message));
		}

		$releases = [];
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}
			if (true === ($item['draft'] ?? false)) {
				continue;
			}
			if (!$allowPrerelease && true === ($item['prerelease'] ?? false)) {
				continue;
			}
			$tagName = $item['tag_name'] ?? null;
			if (!is_string($tagName) || '' === trim($tagName)) {
				continue;
			}
			$notes = $item['body'] ?? ($item['description'] ?? null);
			$sanitizedNotes = is_string($notes) && '' !== trim($notes) ?
				mb_substr(trim($notes), 0, self::MAX_RELEASE_NOTES_LENGTH) :
				null;

			$releases[] = [
				'ref' => trim($tagName),
				'version' => null,
				'releaseNotes' => $sanitizedNotes,
			];
		}

		return $releases;
	}
}
