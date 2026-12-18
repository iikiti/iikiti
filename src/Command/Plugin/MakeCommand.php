<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Plugin;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Plugin\Scaffold\PluginContractStubCatalog;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldConflictDetector;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldNaming;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldPlanner;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldRequest;
use iikiti\CMS\Plugin\Scaffold\RootWiringResult;
use iikiti\CMS\Plugin\Scaffold\RootWiringUpdater;
use iikiti\CMS\Plugin\Scaffold\ScaffoldWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Local developer CLI that scaffolds a validated iikiti plugin (bundled or developer).
 *
 * Intentionally dev/test-only (`#[When]`) and excluded from the HTTP API because
 * it writes PHP and JavaScript source files directly to the local filesystem.
 */
#[AsCommand(
	name: 'iikiti:plugin:make',
	description: 'Scaffold a new iikiti plugin (bundled or developer)',
)]
#[When('dev')]
#[When('test')]
final class MakeCommand extends Command
{
	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
		private readonly PluginScaffoldConflictDetector $conflictDetector,
		private readonly PluginScaffoldPlanner $planner,
		private readonly ScaffoldWriter $writer,
		private readonly RootWiringUpdater $wiringUpdater,
		private readonly PluginValidator $validator,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addArgument('slug', InputArgument::OPTIONAL, 'Plugin slug (lowercase alphanumeric with dashes)')->
			addOption('target', null, InputOption::VALUE_REQUIRED, 'Target type: bundled or developer')->
			addOption('name', null, InputOption::VALUE_REQUIRED, 'Human-readable plugin name')->
			addOption('vendor', null, InputOption::VALUE_REQUIRED, 'Vendor namespace prefix (required for developer; default "iikiti" for bundled)')->
			addOption('namespace', null, InputOption::VALUE_REQUIRED, 'PHP namespace (derived from vendor and slug by default)')->
			addOption('description', null, InputOption::VALUE_REQUIRED, 'Short plugin description')->
			addOption('primary-category', null, InputOption::VALUE_REQUIRED, 'Required unique hierarchical primary category (e.g. security.firewall, ecommerce.payment.stripe)')->
			addOption('secondary-category', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Optional secondary feature categories (repeatable or comma-separated)')->
			addOption('activation-mode', null, InputOption::VALUE_REQUIRED, 'Activation mode: opt_in, default_on, or required')->
			addOption('scope', null, InputOption::VALUE_REQUIRED, 'Plugin scope: site, application, or both')->
			addOption('ui', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'UI entries to scaffold (editor, admin, site; repeatable or comma-separated)')->
			addOption('with', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Contract stubs to generate (repeatable or comma-separated)')->
			addOption('no-wire', null, InputOption::VALUE_NONE, 'Bundled only: print manual wiring steps without editing root files')->
			addOption('enable', null, InputOption::VALUE_NONE, 'Developer only: print enable and cache:clear commands')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'List planned files and wiring edits without writing anything');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		try {
			$request = $this->buildRequest($input, $output);
			$this->conflictDetector->assertNoConflicts($request);
			$plan = $this->planner->plan($request);
		} catch (PluginException|\InvalidArgumentException $exception) {
			$io->error($exception->getMessage());

			return self::FAILURE;
		}

		if ([] !== $plan->impliedStubs) {
			$io->note(sprintf(
				'Automatically added implied contract stub(s) for selected UI entries: %s',
				implode(', ', $plan->impliedStubs),
			));
		}

		try {
			$writtenPaths = $this->writer->write($plan);
		} catch (PluginException $exception) {
			$io->error($exception->getMessage());

			return self::FAILURE;
		}

		if ($request->dryRun) {
			$io->title(sprintf('Dry run: %s (%s)', $request->slug, $request->target));
			$io->section('Planned files');
			$io->listing($writtenPaths);

			if (PluginScaffoldRequest::TARGET_BUNDLED === $request->target) {
				$wiringResult = $this->wiringUpdater->update($request);
				$this->renderWiringOutcome($io, $wiringResult, true);
			}

			$io->success('Dry run complete. No files were written.');

			return self::SUCCESS;
		}

		$io->title(sprintf('Scaffolded plugin: %s (%s)', $request->slug, $request->target));
		$io->section('Created files');
		$io->listing($writtenPaths);

		if (PluginScaffoldRequest::TARGET_BUNDLED === $request->target) {
			$wiringResult = $this->wiringUpdater->update($request);
			$this->renderWiringOutcome($io, $wiringResult, false);
		}

		// Post-write verification: reload manifest, validate manifest & bundle class.
		// On failure, report the written paths and leave them on disk for inspection.
		$pluginPath = $this->projectDir.'/'.$plan->pluginRelativeDir;
		try {
			$reloadedManifest = PluginManifest::fromFile($pluginPath.'/'.PluginManifest::FILENAME);
			$this->validator->validateManifest(
				$reloadedManifest,
				PluginScaffoldRequest::TARGET_BUNDLED === $request->target,
			);
			PluginAutoloader::registerPlugin($reloadedManifest, $pluginPath);
			$this->validator->validateBundleClass($reloadedManifest, $pluginPath);
		} catch (\Throwable $exception) {
			$io->error('Post-write verification failed: '.$exception->getMessage());
			$io->warning('The generated files were left on disk for inspection:');
			$io->listing($writtenPaths);

			return self::FAILURE;
		}

		$this->renderNextSteps($io, $request, $plan->pluginRelativeDir);
		$io->success(sprintf('Plugin "%s" scaffolded and verified.', $request->slug));

		return self::SUCCESS;
	}

	private function buildRequest(InputInterface $input, OutputInterface $output): PluginScaffoldRequest
	{
		$interactive = $input->isInteractive();
		$helper = $this->getQuestionHelper();

		$rawSlug = $input->getArgument('slug');
		$slug = is_string($rawSlug) ? trim($rawSlug) : '';
		if ('' === $slug) {
			if (!$interactive) {
				throw new \InvalidArgumentException('The <slug> argument is required in non-interactive mode.');
			}
			$slugAnswer = $helper->ask($input, $output, new Question('Plugin slug (e.g. iikiti-my-plugin or acme-blog): '));
			$slug = is_string($slugAnswer) ? trim($slugAnswer) : '';
		}

		$rawTarget = $input->getOption('target');
		if (is_string($rawTarget) && '' !== trim($rawTarget)) {
			$target = trim($rawTarget);
		} elseif ($interactive) {
			$targetQuestion = new ChoiceQuestion(
				'Target type',
				PluginScaffoldRequest::ALLOWED_TARGETS,
				0,
			);
			$targetAnswer = $helper->ask($input, $output, $targetQuestion);
			$target = is_string($targetAnswer) ? trim($targetAnswer) : PluginScaffoldRequest::TARGET_BUNDLED;
		} else {
			$target = PluginScaffoldRequest::TARGET_BUNDLED;
		}

		$rawVendor = $input->getOption('vendor');
		$vendor = is_string($rawVendor) && '' !== trim($rawVendor) ? trim($rawVendor) : null;
		if (null === $vendor && PluginScaffoldRequest::TARGET_DEVELOPER === strtolower($target) && $interactive) {
			$vendorAnswer = $helper->ask($input, $output, new Question('Vendor namespace prefix (e.g. Acme): '));
			$vendor = is_string($vendorAnswer) && '' !== trim($vendorAnswer) ? trim($vendorAnswer) : null;
		}

		$rawName = $input->getOption('name');
		$name = is_string($rawName) && '' !== trim($rawName) ? trim($rawName) : null;
		if (null === $name && $interactive && '' !== $slug) {
			$defaultName = null;
			try {
				$defaultName = PluginScaffoldNaming::defaultHumanName($slug);
			} catch (\InvalidArgumentException) {
				// Let PluginScaffoldRequest surface the slug validation error.
			}
			if (null !== $defaultName) {
				$nameAnswer = $helper->ask($input, $output, new Question(sprintf('Human name [%s]: ', $defaultName), $defaultName));
				$name = is_string($nameAnswer) && '' !== trim($nameAnswer) ? trim($nameAnswer) : $defaultName;
			}
		}

		$rawNamespace = $input->getOption('namespace');
		$namespace = is_string($rawNamespace) && '' !== trim($rawNamespace) ? trim($rawNamespace) : null;

		$rawDescription = $input->getOption('description');
		if (is_string($rawDescription)) {
			$description = $rawDescription;
		} elseif ($interactive) {
			$descAnswer = $helper->ask($input, $output, new Question('Description (optional): ', ''));
			$description = is_string($descAnswer) ? $descAnswer : '';
		} else {
			$description = '';
		}

		$rawPrimaryCategory = $input->getOption('primary-category');
		$primaryCategory = is_string($rawPrimaryCategory) && '' !== trim($rawPrimaryCategory) ? trim($rawPrimaryCategory) : null;
		if (null === $primaryCategory && $interactive && '' !== $slug) {
			$candidateCat = str_starts_with($slug, 'iikiti-') ? substr($slug, 7) : $slug;
			$defaultCat = '' !== $candidateCat && 1 === preg_match(PluginManifest::HIERARCHICAL_CATEGORY_PATTERN, $candidateCat) ?
				$candidateCat :
				'plugin.'.$slug;
			$primaryAnswer = $helper->ask($input, $output, new Question(sprintf('Primary category [%s]: ', $defaultCat), $defaultCat));
			$primaryCategory = is_string($primaryAnswer) && '' !== trim($primaryAnswer) ? trim($primaryAnswer) : $defaultCat;
		}

		$rawSecondaryCategories = $input->getOption('secondary-category');
		$secondaryCategories = is_array($rawSecondaryCategories) ? $this->parseCsvOption($rawSecondaryCategories) : [];
		if ([] === $secondaryCategories && $interactive) {
			$secAnswer = $helper->ask($input, $output, new Question('Secondary categories (comma-separated, optional): ', ''));
			if (is_string($secAnswer) && '' !== trim($secAnswer)) {
				$secondaryCategories = $this->parseCsvOption([$secAnswer]);
			}
		}

		$rawActivationMode = $input->getOption('activation-mode');
		if (is_string($rawActivationMode) && '' !== trim($rawActivationMode)) {
			$activationMode = trim($rawActivationMode);
		} elseif ($interactive) {
			$modeQuestion = new ChoiceQuestion(
				'Activation mode',
				[PluginManifest::ACTIVATION_OPT_IN, PluginManifest::ACTIVATION_DEFAULT_ON, PluginManifest::ACTIVATION_REQUIRED],
				0,
			);
			$modeAnswer = $helper->ask($input, $output, $modeQuestion);
			$activationMode = is_string($modeAnswer) ? trim($modeAnswer) : PluginManifest::ACTIVATION_OPT_IN;
		} else {
			$activationMode = PluginManifest::ACTIVATION_OPT_IN;
		}

		$rawScope = $input->getOption('scope');
		if (is_string($rawScope) && '' !== trim($rawScope)) {
			$scope = trim($rawScope);
		} elseif ($interactive) {
			$scopeQuestion = new ChoiceQuestion(
				'Scope',
				[PluginManifest::SCOPE_SITE, PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH],
				0,
			);
			$scopeAnswer = $helper->ask($input, $output, $scopeQuestion);
			$scope = is_string($scopeAnswer) ? trim($scopeAnswer) : PluginManifest::SCOPE_SITE;
		} else {
			$scope = PluginManifest::SCOPE_SITE;
		}

		$rawUi = $input->getOption('ui');
		$uiList = is_array($rawUi) ? $this->parseCsvOption($rawUi) : [];
		if ([] === $uiList && $interactive) {
			$uiAnswer = $helper->ask(
				$input,
				$output,
				new Question(sprintf('UI entries (%s; comma-separated, optional): ', implode(', ', PluginScaffoldRequest::ALLOWED_UI)), ''),
			);
			if (is_string($uiAnswer) && '' !== trim($uiAnswer)) {
				$uiList = $this->parseCsvOption([$uiAnswer]);
			}
		}

		$rawWith = $input->getOption('with');
		$withList = is_array($rawWith) ? $this->parseCsvOption($rawWith) : [];
		if ([] === $withList && $interactive) {
			$withAnswer = $helper->ask(
				$input,
				$output,
				new Question(sprintf('Contract stubs (%s; comma-separated, optional): ', implode(', ', PluginContractStubCatalog::knownKeys())), ''),
			);
			if (is_string($withAnswer) && '' !== trim($withAnswer)) {
				$withList = $this->parseCsvOption([$withAnswer]);
			}
		}

		return new PluginScaffoldRequest(
			slug: $slug,
			target: $target,
			name: $name,
			vendor: $vendor,
			namespace: $namespace,
			description: $description,
			activationMode: $activationMode,
			scope: $scope,
			ui: $uiList,
			with: $withList,
			noWire: (bool) $input->getOption('no-wire'),
			enable: (bool) $input->getOption('enable'),
			dryRun: (bool) $input->getOption('dry-run'),
			primaryCategory: $primaryCategory,
			secondaryCategories: $secondaryCategories,
		);
	}

	/**
	 * @param array<mixed> $rawValues
	 *
	 * @return list<string>
	 */
	private function parseCsvOption(array $rawValues): array
	{
		$parsed = [];
		foreach ($rawValues as $raw) {
			if (!is_string($raw)) {
				continue;
			}
			foreach (explode(',', $raw) as $part) {
				$trimmed = trim($part);
				if ('' !== $trimmed) {
					$parsed[] = $trimmed;
				}
			}
		}

		return $parsed;
	}

	private function getQuestionHelper(): QuestionHelper
	{
		$helperSet = $this->getHelperSet();
		if (null !== $helperSet && $helperSet->has('question')) {
			$helper = $helperSet->get('question');
			if ($helper instanceof QuestionHelper) {
				return $helper;
			}
		}

		return new QuestionHelper();
	}

	private function renderWiringOutcome(
		SymfonyStyle $io,
		RootWiringResult $result,
		bool $dryRun,
	): void {
		if ([] !== $result->updatedFiles) {
			$io->section($dryRun ? 'Planned root wiring edits' : 'Updated root wiring files');
			$io->listing($result->updatedFiles);
		}
		if ([] !== $result->skippedFiles) {
			$io->section('Root wiring already up to date');
			$io->listing($result->skippedFiles);
		}
		if ([] !== $result->manualSteps) {
			$io->section('Manual wiring steps');
			$io->listing($result->manualSteps);
		}
	}

	private function renderNextSteps(SymfonyStyle $io, PluginScaffoldRequest $request, string $pluginRelativeDir): void
	{
		$steps = [];

		if (PluginScaffoldRequest::TARGET_BUNDLED === $request->target) {
			$steps[] = 'composer dump-autoload';
			if ([] !== $request->ui) {
				$steps[] = 'bun run build';
			}
			$steps[] = sprintf('vendor/bin/phpunit tests/Plugin/%s', $request->pascalName);
		} else {
			if ($request->enable) {
				$io->note('Manual developer plugins start in PendingReview state. Enabling via the CLI requires INTERNAL_API_TOKEN and, in non-production environments, PLUGIN_ALLOW_NON_APPROVED=true.');
			}
			$steps[] = sprintf('PLUGIN_ALLOW_NON_APPROVED=true php bin/console iikiti:plugin:enable %s  # requires INTERNAL_API_TOKEN', $request->slug);
			$steps[] = 'php bin/console cache:clear';
			$steps[] = sprintf('vendor/bin/phpunit -c %s/phpunit.xml.dist', $pluginRelativeDir);
		}

		$io->section('Next steps');
		$io->listing($steps);
	}
}
