<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Service;

use iikiti\Extension\Fonts\Model\DetectedFontMetadata;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Inspects OpenType/SFNT tables (`name`, `OS/2`, `head`, `fvar`) to auto-detect
 * font family, subfamily, PostScript name, weight, style, stretch, and variable
 * axes from uploaded WOFF2, WOFF, TTF, and OTF binaries.
 */
final readonly class FontMetadataInspector
{
	private ?string $pyftsubsetBin;

	public function __construct(?string $pyftsubsetBin = null)
	{
		$this->pyftsubsetBin = $pyftsubsetBin ?? new ExecutableFinder()->find('pyftsubset');
	}

	public function inspect(string $bytes, string $format, string $originalFilename): DetectedFontMetadata
	{
		$sfnt = match ($format) {
			'ttf', 'otf' => $bytes,
			'woff' => $this->unwrapWoff1($bytes),
			'woff2' => $this->unwrapWoff2WithPyftsubset($bytes),
			default => null,
		};

		if (null !== $sfnt) {
			$parsed = $this->parseSfntTables($sfnt, $originalFilename);
			if (null !== $parsed) {
				return $parsed;
			}
		}

		return $this->fallbackFromFilename($originalFilename);
	}

	/**
	 * Parses SFNT binary table directory (`name`, `OS/2`, `head`, `fvar`).
	 */
	public function parseSfntTables(string $sfnt, string $originalFilename): ?DetectedFontMetadata
	{
		if (strlen($sfnt) < 12) {
			return null;
		}

		$header = unpack('NsfntVersion/nnumTables', $sfnt);
		if (false === $header) {
			return null;
		}
		$numTables = (int) $header['numTables'];
		if ($numTables <= 0 || $numTables > 256 || strlen($sfnt) < 12 + ($numTables * 16)) {
			return null;
		}

		$tables = [];
		for ($i = 0; $i < $numTables; ++$i) {
			$offset = 12 + ($i * 16);
			$tag = substr($sfnt, $offset, 4);
			$entry = unpack('Nchecksum/NtableOffset/Nlength', substr($sfnt, $offset + 4, 12));
			if (false === $entry) {
				continue;
			}
			$tOffset = (int) $entry['tableOffset'];
			$tLength = (int) $entry['length'];
			if ($tOffset >= 0 && $tLength >= 0 && ($tOffset + $tLength) <= strlen($sfnt)) {
				$tables[$tag] = substr($sfnt, $tOffset, $tLength);
			}
		}

		$names = isset($tables['name']) ? $this->parseNameTable($tables['name']) : [];
		$os2 = isset($tables['OS/2']) ? $this->parseOs2Table($tables['OS/2']) : [];
		$headItalic = isset($tables['head']) && strlen($tables['head']) >= 46 ? ((unpack('n', substr($tables['head'], 44, 2))[1] ?? 0) & 0x02) !== 0 : false;
		$axes = isset($tables['fvar']) ? $this->parseFvarTable($tables['fvar']) : [];

		$fallback = $this->fallbackFromFilename($originalFilename);
		$familyName = $this->sanitizeCssName($names[16] ?? $names[1] ?? $fallback->familyName);
		$subfamilyName = $this->sanitizeCssName($names[17] ?? $names[2] ?? $fallback->subfamilyName);
		$postscriptName = $this->sanitizeCssName($names[6] ?? $fallback->postscriptName);

		$isVariable = [] !== $axes;
		$weight = $os2['weight'] ?? $fallback->weight;
		$stretch = $os2['stretch'] ?? '100%';
		foreach ($axes as $axis) {
			if ('wght' === $axis['tag']) {
				$weight = sprintf('%d %d', (int) round($axis['min']), (int) round($axis['max']));
			} elseif ('wdth' === $axis['tag']) {
				$stretch = sprintf('%d%% %d%%', (int) round($axis['min']), (int) round($axis['max']));
			}
		}

		$isOblique = ($os2['oblique'] ?? false) || str_contains(strtolower($subfamilyName), 'oblique');
		$isItalic = ($os2['italic'] ?? false) || $headItalic || str_contains(strtolower($subfamilyName), 'italic');
		$style = $isOblique ? 'oblique' : ($isItalic ? 'italic' : 'normal');

		return new DetectedFontMetadata(
			familyName: $familyName,
			subfamilyName: '' !== $subfamilyName ? $subfamilyName : 'Regular',
			postscriptName: $postscriptName,
			weight: $weight,
			style: $style,
			stretch: $stretch,
			isVariable: $isVariable,
			axes: $axes,
			categoryGuess: $this->guessCategory($familyName),
		);
	}

	/**
	 * @return array<int, string>
	 */
	private function parseNameTable(string $table): array
	{
		if (strlen($table) < 6) {
			return [];
		}
		$header = unpack('nformat/ncount/nstringOffset', $table);
		if (false === $header) {
			return [];
		}
		$count = (int) $header['count'];
		$stringOffset = (int) $header['stringOffset'];
		$len = strlen($table);
		$names = [];
		$priorities = [];

		for ($i = 0; $i < $count; ++$i) {
			$recOffset = 6 + ($i * 12);
			if (($recOffset + 12) > $len) {
				break;
			}
			$rec = unpack('nplatformID/nencodingID/nlanguageID/nnameID/nlength/noffset', substr($table, $recOffset, 12));
			if (false === $rec) {
				continue;
			}
			$nameId = (int) $rec['nameID'];
			if (!in_array($nameId, [1, 2, 6, 16, 17], true)) {
				continue;
			}
			$sOff = $stringOffset + (int) $rec['offset'];
			$sLen = (int) $rec['length'];
			if ($sOff < 0 || $sLen <= 0 || ($sOff + $sLen) > $len) {
				continue;
			}
			$raw = substr($table, $sOff, $sLen);
			$platformId = (int) $rec['platformID'];
			$langId = (int) $rec['languageID'];

			// Prefer Windows/Unicode English (0x0409) over Mac Roman.
			$priority = match (true) {
				3 === $platformId && 0x0409 === $langId => 3,
				0 === $platformId => 2,
				1 === $platformId && 0 === $langId => 1,
				default => 0,
			};
			if ($priority <= ($priorities[$nameId] ?? -1)) {
				continue;
			}

			$decoded = match ($platformId) {
				0, 3 => @iconv('UTF-16BE', 'UTF-8//IGNORE', $raw),
				default => $raw,
			};
			if (is_string($decoded) && '' !== trim($decoded)) {
				$names[$nameId] = trim($decoded);
				$priorities[$nameId] = $priority;
			}
		}

		return $names;
	}

	/**
	 * @return array{weight?:string,stretch?:string,italic?:bool,oblique?:bool}
	 */
	private function parseOs2Table(string $table): array
	{
		if (strlen($table) < 64) {
			return [];
		}
		$data = unpack('nversion/nxAvgCharWidth/nusWeightClass/nusWidthClass', $table);
		if (false === $data) {
			return [];
		}
		$rawWeight = (int) $data['usWeightClass'];
		$weight = ($rawWeight >= 100 && $rawWeight <= 900) ? (string) $rawWeight : '400';
		$stretch = match ((int) $data['usWidthClass']) {
			1 => '50%',
			2 => '62.5%',
			3 => '75%',
			4 => '87.5%',
			6 => '112.5%',
			7 => '125%',
			8 => '150%',
			9 => '200%',
			default => '100%',
		};
		$fsSelection = unpack('n', substr($table, 62, 2));
		$flags = false !== $fsSelection ? (int) $fsSelection[1] : 0;

		return [
			'weight' => $weight,
			'stretch' => $stretch,
			'italic' => ($flags & 0x0001) !== 0,
			'oblique' => ($flags & 0x0200) !== 0,
		];
	}

	/**
	 * @return list<array{tag:string,min:float,default:float,max:float}>
	 */
	private function parseFvarTable(string $table): array
	{
		if (strlen($table) < 16) {
			return [];
		}
		$hdr = unpack('nmajor/nminor/naxesArrayOffset/ncountSizePairs/naxisCount/naxisSize', $table);
		if (false === $hdr) {
			return [];
		}
		$offset = (int) $hdr['axesArrayOffset'];
		$axisCount = (int) $hdr['axisCount'];
		$axisSize = (int) $hdr['axisSize'];
		if ($axisCount <= 0 || $axisCount > 32 || $axisSize < 20) {
			return [];
		}

		$axes = [];
		for ($i = 0; $i < $axisCount; ++$i) {
			$pos = $offset + ($i * $axisSize);
			if (($pos + 20) > strlen($table)) {
				break;
			}
			$tag = substr($table, $pos, 4);
			$vals = unpack('Nmin/Ndefault/Nmax', substr($table, $pos + 4, 12));
			if (false === $vals) {
				continue;
			}
			$axes[] = [
				'tag' => (string) preg_replace('/[^A-Za-z0-9]/', '', $tag),
				'min' => $this->fixed1616((int) $vals['min']),
				'default' => $this->fixed1616((int) $vals['default']),
				'max' => $this->fixed1616((int) $vals['max']),
			];
		}

		return $axes;
	}

	private function fixed1616(int $raw): float
	{
		if ($raw >= 0x80000000) {
			$raw -= 0x100000000;
		}

		return round($raw / 65536.0, 2);
	}

	private function unwrapWoff1(string $woff): ?string
	{
		if (strlen($woff) < 44 || 'wOFF' !== substr($woff, 0, 4)) {
			return null;
		}
		$hdr = unpack('Nsig/Nflavor/Nlength/nnumTables', $woff);
		if (false === $hdr) {
			return null;
		}
		$numTables = (int) $hdr['numTables'];
		if ($numTables <= 0 || $numTables > 256 || strlen($woff) < 44 + ($numTables * 20)) {
			return null;
		}

		$sfnt = pack('Nnnnn', (int) $hdr['flavor'], $numTables, 0, 0, 0);
		$directory = '';
		$body = '';
		$bodyOffset = 12 + ($numTables * 16);

		$maxTotalBytes = 10_485_760;
		$cumulativeBytes = 0;
		$neededTables = ['name', 'OS/2', 'head', 'fvar'];

		for ($i = 0; $i < $numTables; ++$i) {
			$pos = 44 + ($i * 20);
			$tag = substr($woff, $pos, 4);
			if (!in_array($tag, $neededTables, true)) {
				continue;
			}
			$entry = unpack('Noffset/NcompLength/NorigLength/NorigChecksum', substr($woff, $pos + 4, 16));
			if (false === $entry) {
				continue;
			}
			$tOff = (int) $entry['offset'];
			$cLen = (int) $entry['compLength'];
			$oLen = (int) $entry['origLength'];
			if ($tOff < 0 || $cLen < 0 || ($tOff + $cLen) > strlen($woff) || $oLen > $maxTotalBytes || ($cumulativeBytes + $oLen) > $maxTotalBytes) {
				return null;
			}
			$raw = substr($woff, $tOff, $cLen);
			if ($cLen < $oLen) {
				$inflated = @gzuncompress($raw, $oLen);
				if (false === $inflated) {
					return null;
				}
				$raw = $inflated;
			}
			$cumulativeBytes += strlen($raw);
			$pad = (4 - (strlen($raw) % 4)) % 4;
			$padded = $raw.str_repeat("\0", $pad);
			$directory .= $tag.pack('NNN', (int) $entry['origChecksum'], $bodyOffset, strlen($raw));
			$body .= $padded;
			$bodyOffset += strlen($padded);
		}

		$keptCount = (int) (strlen($directory) / 16);
		if (0 === $keptCount) {
			return null;
		}
		$sfnt = pack('Nnnnn', (int) $hdr['flavor'], $keptCount, 0, 0, 0);
		$adjustedDir = '';
		$delta = ($numTables - $keptCount) * 16;
		for ($j = 0; $j < $keptCount; ++$j) {
			$rec = substr($directory, $j * 16, 16);
			$t = unpack('Nchecksum/Noffset/Nlength', substr($rec, 4, 12));
			if (false !== $t) {
				$adjustedDir .= substr($rec, 0, 4).pack('NNN', (int) $t['checksum'], (int) $t['offset'] - $delta, (int) $t['length']);
			}
		}

		return $sfnt.$adjustedDir.$body;
	}

	private function unwrapWoff2WithPyftsubset(string $woff2): ?string
	{
		if (null === $this->pyftsubsetBin) {
			return null;
		}

		$tmpDir = sys_get_temp_dir().'/iikiti-font-meta-'.bin2hex(random_bytes(8));
		if (!@mkdir($tmpDir, 0o700, true)) {
			return null;
		}

		try {
			$in = $tmpDir.'/in.woff2';
			$out = $tmpDir.'/out.ttf';
			file_put_contents($in, $woff2);

			$process = new Process([
				$this->pyftsubsetBin,
				$in,
				'--unicodes=U+0020',
				'--name-IDs=*',
				'--output-file='.$out,
			]);
			$process->setTimeout(15);
			$process->run();

			if (!$process->isSuccessful() || !is_file($out)) {
				return null;
			}

			$sfnt = file_get_contents($out);

			return false !== $sfnt ? $sfnt : null;
		} catch (\Throwable) {
			return null;
		} finally {
			$this->removeTempDir($tmpDir);
		}
	}

	private function fallbackFromFilename(string $originalFilename): DetectedFontMetadata
	{
		$stem = pathinfo($originalFilename, PATHINFO_FILENAME);
		$clean = trim((string) preg_replace('/[_-]+/', ' ', $stem));
		$lower = strtolower($clean);

		$weight = match (true) {
			str_contains($lower, 'thin') || str_contains($lower, 'hairline') => '100',
			str_contains($lower, 'extralight') || str_contains($lower, 'extra light') || str_contains($lower, 'ultralight') => '200',
			str_contains($lower, 'light') => '300',
			str_contains($lower, 'medium') => '500',
			str_contains($lower, 'semibold') || str_contains($lower, 'semi bold') || str_contains($lower, 'demibold') => '600',
			str_contains($lower, 'extrabold') || str_contains($lower, 'extra bold') || str_contains($lower, 'ultrabold') => '800',
			str_contains($lower, 'black') || str_contains($lower, 'heavy') => '900',
			str_contains($lower, 'bold') => '700',
			default => '400',
		};
		$style = str_contains($lower, 'oblique') ? 'oblique' : (str_contains($lower, 'italic') ? 'italic' : 'normal');
		$isVariable = str_contains($lower, 'variable') || str_contains($lower, 'vf');

		$family = trim((string) preg_replace(
			'/(?:^|\s|(?<=[a-z])(?=[A-Z]))(?:Thin|Hairline|ExtraLight|Extra\s+Light|UltraLight|Light|Regular|Medium|SemiBold|Semi\s+Bold|DemiBold|ExtraBold|Extra\s+Bold|UltraBold|Bold|Black|Heavy|Italic|Oblique|Variable|VF|wght)(?=$|\s|(?=[A-Z]))/',
			'',
			$clean,
		));
		$family = trim((string) preg_replace('/\s+/', ' ', $family));
		$family = $this->sanitizeCssName('' !== $family ? $family : 'Custom Font');

		return new DetectedFontMetadata(
			familyName: $family,
			subfamilyName: 'normal' === $style ? 'Regular' : ucfirst($style),
			postscriptName: $this->sanitizeCssName(str_replace(' ', '', $family)),
			weight: $isVariable ? '100 900' : $weight,
			style: $style,
			stretch: '100%',
			isVariable: $isVariable,
			axes: [],
			categoryGuess: $this->guessCategory($family),
		);
	}

	private function guessCategory(string $familyName): string
	{
		$lower = strtolower($familyName);

		return match (true) {
			str_contains($lower, 'mono') || str_contains($lower, 'code') || str_contains($lower, 'courier') || str_contains($lower, 'consolas') => 'monospace',
			str_contains($lower, 'serif') || str_contains($lower, 'garamond') || str_contains($lower, 'playfair') || str_contains($lower, 'merriweather') || str_contains($lower, 'lora') => 'serif',
			str_contains($lower, 'script') || str_contains($lower, 'hand') || str_contains($lower, 'cursive') => 'handwriting',
			default => 'sans-serif',
		};
	}

	private function sanitizeCssName(string $name): string
	{
		$clean = (string) preg_replace('/[^A-Za-z0-9 _-]/', '', $name);
		$clean = trim((string) preg_replace('/\s+/', ' ', $clean));

		return '' !== $clean ? substr($clean, 0, 64) : 'Custom Font';
	}

	private function removeTempDir(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		$entries = scandir($dir);
		foreach (false !== $entries ? $entries : [] as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}
			@unlink($dir.'/'.$entry);
		}
		@rmdir($dir);
	}
}
