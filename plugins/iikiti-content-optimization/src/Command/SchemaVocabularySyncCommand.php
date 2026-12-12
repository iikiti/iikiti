<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Command;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaVocabularyCompiler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand(
	name: 'iikiti:seo:schema:sync',
	description: 'Compile the official Schema.org JSON-LD release into OPcache-friendly local PHP shards.',
)]
final class SchemaVocabularySyncCommand extends Command
{
	private const DEFAULT_SOURCE = 'https://schema.org/version/latest/schemaorg-current-https.jsonld';
	private const MAX_RESPONSE_BYTES = 25 * 1024 * 1024;

	public function __construct(
		private readonly SchemaVocabularyCompiler $compiler,
		private readonly ?HttpClientInterface $httpClient = null,
		private readonly string $schemaResourceDir = __DIR__.'/../../resources/schema',
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('source', null, InputOption::VALUE_REQUIRED, 'Local path or https:// URL to schemaorg-current-https.jsonld', self::DEFAULT_SOURCE)->
			addOption('version-label', null, InputOption::VALUE_REQUIRED, 'Schema.org release version label', 'latest');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$source = trim((string) $input->getOption('source'));
		$version = (string) $input->getOption('version-label');

		if (1 === preg_match('#^https?://#i', $source)) {
			if (null === UriHelper::parseAbsoluteAuthorityUrl($source, ['https'], allowCredentials: false, maxLength: 2048)) {
				$output->writeln('<error>Source URL must be a valid https:// URL without credentials.</error>');

				return Command::FAILURE;
			}
			$client = $this->httpClient ?? new NoPrivateNetworkHttpClient(HttpClient::create());
			try {
				$response = $client->request('GET', $source, [
					'timeout' => 30,
					'max_redirects' => 0,
					'headers' => ['User-Agent' => 'iikiti-schema-sync/1.0'],
				]);
				$raw = $response->getContent();
			} catch (\Throwable $e) {
				$output->writeln(sprintf('<error>Failed to fetch Schema.org URL: %s</error>', $e->getMessage()));

				return Command::FAILURE;
			}
		} else {
			if (str_contains($source, '://')) {
				$output->writeln('<error>Stream wrappers are not allowed for local source paths.</error>');

				return Command::FAILURE;
			}
			$real = realpath($source);
			if (false === $real || !is_file($real) || !is_readable($real)) {
				$output->writeln(sprintf('<error>Local source file "%s" is not readable.</error>', $source));

				return Command::FAILURE;
			}
			$raw = file_get_contents($real);
		}

		if (!is_string($raw) || '' === $raw || strlen($raw) > self::MAX_RESPONSE_BYTES) {
			$output->writeln('<error>Schema.org JSON-LD source is empty or exceeds the 25 MiB limit.</error>');

			return Command::FAILURE;
		}

		$decoded = json_decode($raw, true);
		if (!is_array($decoded) || !is_array($decoded['@graph'] ?? null)) {
			$output->writeln('<error>Source is not a valid Schema.org JSON-LD @graph document.</error>');

			return Command::FAILURE;
		}

		$compiled = $this->compiler->compile($decoded, $version);
		$this->compiler->writeShards($compiled, $this->schemaResourceDir);

		$meta = $compiled['meta'];
		$output->writeln(sprintf(
			'<info>Compiled Schema.org (%s): %d types, %d properties, %d enumerations -> %s</info>',
			$meta['releaseVersion'],
			$meta['typeCount'],
			$meta['propertyCount'],
			$meta['enumerationCount'],
			$this->schemaResourceDir,
		));

		return Command::SUCCESS;
	}
}
