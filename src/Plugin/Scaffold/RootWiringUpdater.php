<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Performs idempotent, formatting-preserving text-insert edits to host root
 * configuration files (`composer.json`, `phpstan.neon`, and
 * `assets/build/esm-entries.json`) for bundled plugins.
 *
 * When an anchor cannot be found or post-edit validation fails, the file is
 * left untouched and a clear manual step is returned instead.
 */
#[When('dev')]
#[When('test')]
final class RootWiringUpdater
{
	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
	) {
	}

	public function update(PluginScaffoldRequest $request): RootWiringResult
	{
		if (PluginScaffoldRequest::TARGET_BUNDLED !== $request->target) {
			return new RootWiringResult();
		}

		if ($request->noWire) {
			return new RootWiringResult(manualSteps: $this->allManualSteps($request));
		}

		$updated = [];
		$skipped = [];
		$manual = [];

		$this->updateComposerJson($request, $updated, $skipped, $manual);
		$this->updatePhpstanNeon($request, $updated, $skipped, $manual);

		if ([] !== $request->ui) {
			$this->updateEsmEntriesJson($request, $updated, $skipped, $manual);
		}

		return new RootWiringResult(
			updatedFiles: $updated,
			skippedFiles: $skipped,
			manualSteps: $manual,
		);
	}

	/**
	 * @return list<string>
	 */
	public function allManualSteps(PluginScaffoldRequest $request): array
	{
		$steps = [
			$this->composerManualStep($request),
			$this->phpstanManualStep($request),
		];
		if ([] !== $request->ui) {
			$steps[] = $this->esmManualStep($request, $request->ui);
		}

		return $steps;
	}

	/**
	 * @param list<string> $updated
	 * @param list<string> $skipped
	 * @param list<string> $manual
	 */
	private function updateComposerJson(
		PluginScaffoldRequest $request,
		array &$updated,
		array &$skipped,
		array &$manual,
	): void {
		$path = $this->projectDir.'/composer.json';
		if (!is_file($path)) {
			$manual[] = $this->composerManualStep($request);

			return;
		}

		$contents = file_get_contents($path);
		if (false === $contents) {
			$manual[] = $this->composerManualStep($request);

			return;
		}

		$psr4Key = $request->namespace.'\\';
		$psr4Value = 'plugins/'.$request->slug.'/src/';

		try {
			$decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			$manual[] = $this->composerManualStep($request);

			return;
		}

		if (!is_array($decoded) || !isset($decoded['autoload']['psr-4']) || !is_array($decoded['autoload']['psr-4'])) {
			$manual[] = $this->composerManualStep($request);

			return;
		}

		foreach ($decoded['autoload']['psr-4'] as $existingKey => $_) {
			if (is_string($existingKey) && strtolower(trim($existingKey, '\\')) === strtolower(trim($psr4Key, '\\'))) {
				$skipped[] = 'composer.json';

				return;
			}
		}

		$pattern = '/^([ \t]+)"iikiti\\\\\\\\Extension\\\\\\\\[^"]+":\s*"plugins\/[^"]+"(,?)(\r?)$/m';
		if (1 > preg_match_all($pattern, $contents, $matches, PREG_OFFSET_CAPTURE)) {
			$manual[] = $this->composerManualStep($request);

			return;
		}

		$lastIndex = count($matches[0]) - 1;
		$anchorFull = $matches[0][$lastIndex][0];
		$anchorOffset = $matches[0][$lastIndex][1];
		$indent = $matches[1][$lastIndex][0];
		$hadTrailingComma = ',' === $matches[2][$lastIndex][0];
		$cr = $matches[3][$lastIndex][0];
		$eol = '' !== $cr ? "\r\n" : "\n";

		$anchorWithoutCr = rtrim($anchorFull, "\r");
		$anchorWithComma = $hadTrailingComma ? $anchorWithoutCr : $anchorWithoutCr.',';

		$encodedKey = json_encode($psr4Key, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$encodedVal = json_encode($psr4Value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$newLine = sprintf('%s%s: %s%s', $indent, $encodedKey, $encodedVal, $hadTrailingComma ? ',' : '');

		$replacement = $anchorWithComma.$eol.$newLine.$cr;
		$candidate = substr_replace($contents, $replacement, $anchorOffset, strlen($anchorFull));

		try {
			$verified = json_decode($candidate, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			$manual[] = $this->composerManualStep($request);

			return;
		}

		if (!is_array($verified) || !isset($verified['autoload']['psr-4'][$psr4Key])) {
			$manual[] = $this->composerManualStep($request);

			return;
		}

		if (!$request->dryRun && !$this->writeFileAtomically($path, $candidate)) {
			$manual[] = $this->composerManualStep($request);

			return;
		}
		$updated[] = 'composer.json';
	}

	/**
	 * @param list<string> $updated
	 * @param list<string> $skipped
	 * @param list<string> $manual
	 */
	private function updatePhpstanNeon(
		PluginScaffoldRequest $request,
		array &$updated,
		array &$skipped,
		array &$manual,
	): void {
		$path = $this->projectDir.'/phpstan.neon';
		if (!is_file($path)) {
			$manual[] = $this->phpstanManualStep($request);

			return;
		}

		$contents = file_get_contents($path);
		if (false === $contents) {
			$manual[] = $this->phpstanManualStep($request);

			return;
		}

		$targetPath = 'plugins/'.$request->slug.'/src';
		$existsPattern = '/^[ \t]+-\s+'.preg_quote($targetPath, '/').'[ \t]*\r?$/m';
		if (1 === preg_match($existsPattern, $contents)) {
			$skipped[] = 'phpstan.neon';

			return;
		}

		$anchorPattern = '/^([ \t]+)-\s+plugins\/[^\s]+\/src(\r?)$/m';
		if (1 > preg_match_all($anchorPattern, $contents, $matches, PREG_OFFSET_CAPTURE)) {
			$manual[] = $this->phpstanManualStep($request);

			return;
		}

		$lastIndex = count($matches[0]) - 1;
		$anchorFull = $matches[0][$lastIndex][0];
		$anchorOffset = $matches[0][$lastIndex][1];
		$indent = $matches[1][$lastIndex][0];
		$cr = $matches[2][$lastIndex][0];
		$eol = '' !== $cr ? "\r\n" : "\n";

		$anchorWithoutCr = rtrim($anchorFull, "\r");
		$replacement = $anchorWithoutCr.$eol.$indent.'- '.$targetPath.$cr;
		$candidate = substr_replace($contents, $replacement, $anchorOffset, strlen($anchorFull));

		if (!$request->dryRun && !$this->writeFileAtomically($path, $candidate)) {
			$manual[] = $this->phpstanManualStep($request);

			return;
		}
		$updated[] = 'phpstan.neon';
	}

	/**
	 * @param list<string> $updated
	 * @param list<string> $skipped
	 * @param list<string> $manual
	 */
	private function updateEsmEntriesJson(
		PluginScaffoldRequest $request,
		array &$updated,
		array &$skipped,
		array &$manual,
	): void {
		$path = $this->projectDir.'/assets/build/esm-entries.json';
		if (!is_file($path)) {
			$manual[] = $this->esmManualStep($request, $request->ui);

			return;
		}

		$contents = file_get_contents($path);
		if (false === $contents) {
			$manual[] = $this->esmManualStep($request, $request->ui);

			return;
		}

		try {
			$decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			$manual[] = $this->esmManualStep($request, $request->ui);

			return;
		}

		if (!is_array($decoded) || !array_is_list($decoded)) {
			$manual[] = $this->esmManualStep($request, $request->ui);

			return;
		}

		$existingEntries = [];
		foreach ($decoded as $item) {
			if (is_array($item) && isset($item['entry']) && is_string($item['entry'])) {
				$existingEntries[$item['entry']] = true;
			}
		}

		$missingUi = [];
		foreach ($request->ui as $uiKey) {
			$entryPath = sprintf('./plugins/%s/assets/%s/index.js', $request->slug, $uiKey);
			if (!isset($existingEntries[$entryPath])) {
				$missingUi[] = $uiKey;
			}
		}

		if ([] === $missingUi) {
			$skipped[] = 'assets/build/esm-entries.json';

			return;
		}

		$eol = str_contains($contents, "\r\n") ? "\r\n" : "\n";
		$closingBracketPos = strrpos($contents, ']');
		if (false === $closingBracketPos) {
			$manual[] = $this->esmManualStep($request, $missingUi);

			return;
		}

		$blocks = [];
		foreach ($missingUi as $uiKey) {
			$entryPath = sprintf('./plugins/%s/assets/%s/index.js', $request->slug, $uiKey);
			$outputPath = sprintf('plugins/%s/public/dist', $request->slug);
			$filename = sprintf('%s.js', $uiKey);
			$blocks[] = implode($eol, [
				"\t{",
				"\t\t\"entry\": ".json_encode($entryPath, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).',',
				"\t\t\"outputPath\": ".json_encode($outputPath, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).',',
				"\t\t\"filename\": ".json_encode($filename, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
				"\t}",
			]);
		}

		$beforeClosing = substr($contents, 0, $closingBracketPos);
		$afterClosing = substr($contents, $closingBracketPos);

		if ([] === $decoded) {
			$candidate = rtrim($beforeClosing).$eol.implode(','.$eol, $blocks).$eol.$afterClosing;
		} else {
			$lastBracePos = strrpos($beforeClosing, '}');
			if (false === $lastBracePos) {
				$manual[] = $this->esmManualStep($request, $missingUi);

				return;
			}
			$prefix = substr($beforeClosing, 0, $lastBracePos + 1);
			$candidate = $prefix.','.$eol.implode(','.$eol, $blocks).$eol.$afterClosing;
		}

		try {
			$verified = json_decode($candidate, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			$manual[] = $this->esmManualStep($request, $missingUi);

			return;
		}

		if (!is_array($verified) || !array_is_list($verified)) {
			$manual[] = $this->esmManualStep($request, $missingUi);

			return;
		}

		if (!$request->dryRun && !$this->writeFileAtomically($path, $candidate)) {
			$manual[] = $this->esmManualStep($request, $missingUi);

			return;
		}
		$updated[] = 'assets/build/esm-entries.json';
	}

	private function writeFileAtomically(string $path, string $contents): bool
	{
		if (is_link($path)) {
			return false;
		}

		$realProjectDir = realpath($this->projectDir);
		$realPath = realpath($path);
		if (false === $realProjectDir || false === $realPath) {
			return false;
		}

		if (!str_starts_with($realPath, $realProjectDir.DIRECTORY_SEPARATOR)) {
			return false;
		}

		$tmpPath = $realPath.'.scaffold-tmp-'.bin2hex(random_bytes(6));
		if (false === @file_put_contents($tmpPath, $contents)) {
			@unlink($tmpPath);

			return false;
		}

		$perms = @fileperms($realPath);
		if (false !== $perms) {
			@chmod($tmpPath, $perms & 0o777);
		}

		if (!@rename($tmpPath, $realPath)) {
			@unlink($tmpPath);

			return false;
		}

		return true;
	}

	private function composerManualStep(PluginScaffoldRequest $request): string
	{
		return sprintf(
			'Add `"%s\\\\": "plugins/%s/src/"` to `autoload.psr-4` in composer.json.',
			str_replace('\\', '\\\\', $request->namespace),
			$request->slug,
		);
	}

	private function phpstanManualStep(PluginScaffoldRequest $request): string
	{
		return sprintf('Add `- plugins/%s/src` to `parameters.paths` in phpstan.neon.', $request->slug);
	}

	/**
	 * @param list<string> $uiKeys
	 */
	private function esmManualStep(PluginScaffoldRequest $request, array $uiKeys): string
	{
		$entries = array_map(
			static fn (string $uiKey): string => sprintf(
				'{"entry":"./plugins/%s/assets/%s/index.js","outputPath":"plugins/%s/public/dist","filename":"%s.js"}',
				$request->slug,
				$uiKey,
				$request->slug,
				$uiKey,
			),
			$uiKeys,
		);

		return sprintf('Add %s to assets/build/esm-entries.json.', implode(', ', $entries));
	}
}
