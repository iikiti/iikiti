<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Document;

use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Field\FormSignatureValidator;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityPolicy;

/**
 * Renders form PDF HTML from built-in Twig templates or sandboxed custom admin templates.
 * Writes validated drawn PNG signature bytes into an isolated per-render `0700` chroot directory
 * and returns the directory path so the caller can clean it up in a `finally` block.
 */
final readonly class FormDocumentTemplateRenderer
{
	public const array BUILTIN_TEMPLATES = [
		'receipt' => '@Forms/pdf/receipt.html.twig',
		'contract' => '@Forms/pdf/contract.html.twig',
	];

	public function __construct(
		private Environment $twig,
	) {
	}

	/**
	 * @return array{html: string, chrootDir: string}
	 */
	public function render(
		FormDefinition $form,
		FormSubmission $submission,
		string $templateKey = 'receipt',
		?string $customTemplateBody = null,
	): array {
		$chrootDir = sys_get_temp_dir().'/iikiti_pdf_'.bin2hex(random_bytes(12));
		if (!mkdir($chrootDir, 0o700, true) && !is_dir($chrootDir)) {
			throw new \RuntimeException('Unable to create isolated PDF render directory.');
		}

		try {
			$context = $this->buildTemplateContext($form, $submission, $chrootDir);

			if (null !== $customTemplateBody && '' !== trim($customTemplateBody)) {
				$html = $this->renderSandboxedCustomTemplate($customTemplateBody, $context);
			} else {
				$twigTemplate = self::BUILTIN_TEMPLATES[$templateKey] ?? self::BUILTIN_TEMPLATES['receipt'];
				$html = $this->twig->render($twigTemplate, $context);
			}

			return ['html' => $html, 'chrootDir' => $chrootDir];
		} catch (\Throwable $e) {
			self::cleanupDirectory($chrootDir);

			throw $e;
		}
	}

	/**
	 * Renders an untrusted/admin-authored Twig template string with a strict SandboxExtension policy:
	 * only `if`/`for` tags, safe formatting filters, and ZERO arbitrary method calls.
	 *
	 * @param array<string, mixed> $context
	 */
	public function renderSandboxedCustomTemplate(string $templateSource, array $context): string
	{
		$policy = new SecurityPolicy(
			allowedTags: ['if', 'for', 'set'],
			allowedFilters: ['escape', 'e', 'upper', 'lower', 'title', 'date', 'number_format', 'default', 'nl2br', 'trim'],
			allowedMethods: [],
			allowedProperties: [],
			allowedFunctions: [],
		);
		$sandbox = new SandboxExtension($policy, sandboxed: true);
		$env = new Environment(new ArrayLoader(['custom.html.twig' => $templateSource]), [
			'autoescape' => 'html',
			'strict_variables' => false,
		]);
		$env->addExtension($sandbox);

		return $env->render('custom.html.twig', $context);
	}

	public static function cleanupDirectory(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		$items = @scandir($dir);
		if (is_array($items)) {
			foreach ($items as $item) {
				if ('.' === $item || '..' === $item) {
					continue;
				}
				$path = $dir.'/'.$item;
				if (is_file($path) || is_link($path)) {
					@unlink($path);
				}
			}
		}
		@rmdir($dir);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildTemplateContext(FormDefinition $form, FormSubmission $submission, string $chrootDir): array
	{
		$labels = [];
		$types = [];
		foreach ($form->getFieldsSchema() as $fieldDef) {
			$name = is_string($fieldDef['name'] ?? null) ? $fieldDef['name'] : '';
			if ('' === $name) {
				continue;
			}
			$labels[$name] = is_string($fieldDef['label'] ?? null) && '' !== trim($fieldDef['label']) ? trim($fieldDef['label']) : $name;
			$types[$name] = is_string($fieldDef['type'] ?? null) ? $fieldDef['type'] : 'text';
		}

		$fields = [];
		$signatures = [];
		foreach ($submission->getPayload() as $key => $val) {
			$type = $types[$key] ?? 'text';
			if ('password' === $type) {
				continue;
			}
			$label = $labels[$key] ?? $key;

			if ('signature' === $type && is_array($val)) {
				if (($val['mode'] ?? null) === 'drawn') {
					$pngBytes = FormSignatureValidator::decodeValidatedPngBytes($val);
					if (null !== $pngBytes) {
						$filename = 'sig_'.hash('sha256', $pngBytes).'.png';
						$realChroot = realpath($chrootDir);
						$dirPrefix = false !== $realChroot ? $realChroot : $chrootDir;
						$path = $dirPrefix.'/'.$filename;
						file_put_contents($path, $pngBytes);
						$row = ['label' => $label, 'kind' => 'signature_drawn', 'localPath' => 'file://'.$path, 'value' => ''];
						$fields[] = $row;
						$signatures[] = $row;
						continue;
					}
				} elseif (($val['mode'] ?? null) === 'typed' && is_string($val['text'] ?? null)) {
					$row = ['label' => $label, 'kind' => 'signature_typed', 'localPath' => null, 'value' => $val['text']];
					$fields[] = $row;
					$signatures[] = $row;
					continue;
				}
			}

			$display = $this->formatFieldValue($val);
			$fields[] = ['label' => $label, 'kind' => 'text', 'localPath' => null, 'value' => $display];
		}

		$payment = null;
		$meta = $submission->getMetaJson();
		if (is_array($meta['payment'] ?? null)) {
			$p = $meta['payment'];
			$minor = (int) ($p['amountMinor'] ?? 0);
			$currency = is_string($p['currencyCode'] ?? null) ? strtoupper($p['currencyCode']) : 'USD';
			$zeroDecimal = in_array($currency, ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true);
			$payment = [
				'state' => is_string($p['state'] ?? null) ? $p['state'] : 'unknown',
				'amountMinor' => $minor,
				'amountFormatted' => $zeroDecimal ? number_format($minor, 0) : number_format($minor / 100, 2),
				'currencyCode' => $currency,
				'gatewayCode' => is_string($p['gatewayCode'] ?? null) ? $p['gatewayCode'] : '',
				'gatewayReference' => is_string($p['gatewayReference'] ?? null) ? $p['gatewayReference'] : null,
			];
		}

		return [
			'formTitle' => $form->getTitle(),
			'formSlug' => $form->getSlug(),
			'description' => $form->getDescription(),
			'submissionUuid' => $submission->getSubmissionUuid(),
			'submittedAt' => $submission->getCreatedAt()->format('Y-m-d H:i:s T'),
			'fields' => $fields,
			'signatures' => $signatures,
			'payment' => $payment,
		];
	}

	private function formatFieldValue(mixed $val): string
	{
		if (is_scalar($val)) {
			return is_bool($val) ? ($val ? 'Yes' : 'No') : (string) $val;
		}
		if (is_array($val)) {
			$parts = [];
			foreach ($val as $k => $v) {
				if (is_scalar($v)) {
					$parts[] = is_int($k) ? (string) $v : sprintf('%s: %s', $k, (string) $v);
				} elseif (is_array($v)) {
					$nested = $this->formatFieldValue($v);
					if ('' !== $nested) {
						$parts[] = is_int($k) ? $nested : sprintf('%s: %s', $k, $nested);
					}
				}
			}

			return implode(', ', $parts);
		}

		return '';
	}
}
