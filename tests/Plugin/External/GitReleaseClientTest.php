<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\External;

use iikiti\CMS\Plugin\External\Git\GitReleaseClient;
use iikiti\CMS\Plugin\External\Model\ExternalAuthType;
use iikiti\CMS\Plugin\External\Model\ExternalGitHostType;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GitReleaseClientTest extends TestCase
{
	public function testParsesGitHubReleasesAndFiltersDraftsAndPrereleases(): void
	{
		$capturedHeaders = [];
		$client = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedHeaders): MockResponse {
			$capturedHeaders = $options['normalized_headers'] ?? [];
			self::assertSame('https://api.github.com/repos/acme/my-plugin/releases?per_page=50', $url);

			return new MockResponse(json_encode([
				['tag_name' => 'v2.0.0-draft', 'draft' => true, 'prerelease' => false, 'body' => 'draft'],
				['tag_name' => 'v1.4.0-rc.1', 'draft' => false, 'prerelease' => true, 'body' => 'rc'],
				['tag_name' => 'v1.3.0', 'draft' => false, 'prerelease' => false, 'body' => 'Stable release notes'],
			], JSON_THROW_ON_ERROR));
		});

		$releaseClient = new GitReleaseClient($client, allowPrivateNetwork: true);
		$creds = new ExternalSourceCredentials(ExternalAuthType::HttpsToken, token: 'ghp_testtoken123');
		$releases = $releaseClient->fetchReleases(
			ExternalGitHostType::GitHub,
			'https',
			'github.com',
			null,
			'acme/my-plugin',
			allowPrerelease: false,
			credentials: $creds,
		);

		self::assertCount(1, $releases);
		self::assertSame('v1.3.0', $releases[0]['ref']);
		self::assertSame('Stable release notes', $releases[0]['releaseNotes']);
		self::assertContains('Authorization: Bearer ghp_testtoken123', $capturedHeaders['authorization'] ?? []);
	}

	public function testParsesGitLabReleases(): void
	{
		$client = new MockHttpClient(function (string $method, string $url): MockResponse {
			self::assertSame('https://gitlab.com/api/v4/projects/acme%2Fmy-plugin/releases?per_page=50', $url);

			return new MockResponse(json_encode([
				['tag_name' => 'v1.1.0', 'description' => 'GitLab release'],
			], JSON_THROW_ON_ERROR));
		});

		$releaseClient = new GitReleaseClient($client, allowPrivateNetwork: true);
		$releases = $releaseClient->fetchReleases(
			ExternalGitHostType::GitLab,
			'https',
			'gitlab.com',
			null,
			'acme/my-plugin',
			allowPrerelease: false,
			credentials: null,
		);

		self::assertCount(1, $releases);
		self::assertSame('v1.1.0', $releases[0]['ref']);
		self::assertSame('GitLab release', $releases[0]['releaseNotes']);
	}
}
