<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountHeadTagContributor;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\ShellRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\TemplateRepository;
use iikiti\CMS\Service\ResponseHeaderResolver;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Site-aware post-deploy / post-cache:clear warmup command.
 *
 * Aligns SiteRegistry (empty for domain lookup, pushed per site for site-scoped
 * queries) and PublishedContentContext ('live') with live anonymous HTTP traffic
 * so warmed cache keys match real requests.
 */
#[AsCommand(
	name: 'iikiti:cache:warm',
	description: 'Warm Doctrine metadata, global application, and per-site bootstrap caches',
)]
final class CacheWarmCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $em,
		private readonly SiteRegistry $siteRegistry,
		private readonly SiteRepository $sites,
		private readonly ApplicationRepository $applications,
		private readonly TemplateRepository $templates,
		private readonly ShellRepository $shells,
		private readonly ResponseHeaderResolver $responseHeaders,
		private readonly PublishedContentContext $publishedContext,
		private readonly ?ConnectedAccountHeadTagContributor $connectedAccounts = null,
		private readonly ?HttpClientInterface $httpClient = null,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'api',
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_OPTIONAL, 'Restrict warmup to a single site domain')->
			addOption('http-origin', null, InputOption::VALUE_OPTIONAL, 'Optional origin URL (e.g. https://example.com) for anonymous homepage smoke GETs');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		if ('consumer' === $this->applicationRole) {
			$io->error('iikiti:cache:warm requires APPLICATION_ROLE=api for database cache warmup.');

			return Command::FAILURE;
		}

		$siteFilter = $input->getOption('site');
		$siteFilter = is_string($siteFilter) && '' !== trim($siteFilter) ? strtolower(trim($siteFilter)) : null;
		$httpOrigin = $input->getOption('http-origin');
		$httpOrigin = is_string($httpOrigin) && '' !== trim($httpOrigin) ? rtrim(trim($httpOrigin), '/') : null;

		if (null !== $httpOrigin && !$this->isValidHttpOrigin($httpOrigin)) {
			$io->error('Invalid --http-origin URL (must be http(s) origin without credentials/path/query/fragment; https required in prod).');

			return Command::INVALID;
		}

		$this->siteRegistry->ensureInitialized();

		// 1. Warm Doctrine metadata & discriminator map + global Application.
		$this->em->getClassMetadata(DbObject::class);
		$this->applications->findFirstWithProperties();

		/** @var list<Site> $allSites */
		$allSites = $this->sites->findAll();
		$warmedSites = 0;

		foreach ($allSites as $site) {
			$domains = $this->extractSiteDomains($site, $siteFilter);
			if ([] === $domains) {
				continue;
			}

			// 2. Warm domain lookup & host-keyed response headers with SiteRegistry empty (siteId = 0),
			// matching live SiteRegistry::populate() and proxied outer requests.
			foreach ($domains as $domain) {
				$this->sites->findByDomain($domain);
				$syntheticRequest = Request::create('https://'.$domain.'/');
				$syntheticResponse = new Response('', Response::HTTP_OK, ['Content-Type' => 'text/html; charset=UTF-8']);
				try {
					$this->responseHeaders->resolve($syntheticRequest, $syntheticResponse, useCurrentSite: false);
				} catch (\Throwable) {
					// Ignore sites without an application configured.
				}
			}

			$primaryDomain = $domains[0];
			$primaryRequest = Request::create('https://'.$primaryDomain.'/');
			$primaryResponse = new Response('', Response::HTTP_OK, ['Content-Type' => 'text/html; charset=UTF-8']);

			// 3. Push Site onto SiteRegistry and run per-site bootstrap warmup under 'live' publishing scope.
			SiteRegistry::pushSite($site);
			try {
				$this->publishedContext->runLiveOnly(function () use ($site, $primaryRequest, $primaryResponse): void {
					$app = $this->sites->getApplicationBySite($site);
					if ($app instanceof Application && null !== $app->getId()) {
						$this->applications->findByIdWithProperties($app->getId());
					}
					$templates = $this->templates->findBySiteWithProperties($site);
					$this->shells->findAllWithProperties();
					try {
						$this->responseHeaders->resolve($primaryRequest, $primaryResponse, useCurrentSite: true);
					} catch (\Throwable) {
						// Ignore sites without header policy.
					}
					if (null !== $this->connectedAccounts) {
						$this->connectedAccounts->contribute($primaryRequest, $site, null, $templates[0] ?? new Template(), false, []);
					}
				});
			} finally {
				SiteRegistry::popSite();
			}

			if (null !== $httpOrigin && null !== $this->httpClient) {
				foreach ($domains as $domain) {
					try {
						$response = $this->httpClient->request('GET', $httpOrigin.'/', [
							'headers' => ['Host' => $domain],
							'max_redirects' => 0,
							'timeout' => 5.0,
						]);
						$status = $response->getStatusCode();
						if (200 !== $status) {
							$io->warning(sprintf('HTTP warmup for %s returned status %d.', $domain, $status));
						}
					} catch (\Throwable $exception) {
						$io->warning(sprintf('HTTP warmup for %s failed: %s', $domain, $exception->getMessage()));
					}
				}
			}

			++$warmedSites;
		}

		$io->success(sprintf('Warmed metadata and bootstrap caches for %d site(s).', $warmedSites));

		return Command::SUCCESS;
	}

	/**
	 * @return list<string>
	 */
	private function extractSiteDomains(Site $site, ?string $siteFilter): array
	{
		$raw = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
		$candidates = is_string($raw) ? [$raw] : (is_array($raw) ? $raw : []);
		$domains = [];
		foreach ($candidates as $candidate) {
			if (!is_string($candidate)) {
				continue;
			}
			$normalized = strtolower(trim($candidate));
			if ('' === $normalized || !UriHelper::isValidHost($normalized, allowPort: true)) {
				continue;
			}
			if (null !== $siteFilter && $normalized !== $siteFilter) {
				continue;
			}
			$domains[] = $normalized;
		}

		return array_values(array_unique($domains));
	}

	private function isValidHttpOrigin(string $origin): bool
	{
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($origin, ['https', 'http'], allowCredentials: false, allowQuery: false, allowFragment: false);
		if (null === $parsed || '' !== trim($parsed->getPath(), '/')) {
			return false;
		}
		if ('prod' === $this->environment && 'http' === $parsed->getScheme()) {
			return false;
		}

		return true;
	}
}
