<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

/**
 * Fibonacci integer & range encoding per IAB GPP specification.
 */
final class FibonacciCodec
{
	public static function encodeInt(int $value): string
	{
		if ($value <= 0) {
			return '11';
		}
		$fib = [1, 2];
		while (end($fib) <= $value) {
			$n = count($fib);
			$fib[] = $fib[$n - 1] + $fib[$n - 2];
		}
		// Remove the last fib that exceeded value.
		array_pop($fib);
		$bits = array_fill(0, count($fib), '0');
		$remaining = $value;
		for ($i = count($fib) - 1; $i >= 0; --$i) {
			if ($fib[$i] <= $remaining) {
				$bits[$i] = '1';
				$remaining -= $fib[$i];
			}
		}

		return implode('', $bits).'1';
	}

	public static function decodeInt(BitReader $reader): int
	{
		$fib = [1, 2];
		$bits = [];
		$prev = 0;
		while ($reader->remainingBits() > 0) {
			$b = $reader->readInt(1);
			if (1 === $b && 1 === $prev) {
				break;
			}
			$bits[] = $b;
			$prev = $b;
		}
		while (count($fib) < count($bits)) {
			$n = count($fib);
			$fib[] = $fib[$n - 1] + $fib[$n - 2];
		}
		$value = 0;
		foreach ($bits as $i => $b) {
			if (1 === $b) {
				$value += $fib[$i];
			}
		}

		return $value;
	}

	/**
	 * @param list<int> $ids Sorted positive section IDs
	 */
	public static function encodeRange(array $ids): string
	{
		$sorted = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
		sort($sorted);

		$ranges = [];
		$count = count($sorted);
		$i = 0;
		while ($i < $count) {
			$start = $sorted[$i];
			$end = $start;
			while ($i + 1 < $count && $sorted[$i + 1] === $end + 1) {
				++$i;
				$end = $sorted[$i];
			}
			$ranges[] = [$start, $end];
			++$i;
		}

		$writer = new BitWriter();
		$writer->writeInt(count($ranges), 12);
		$prev = 0;
		foreach ($ranges as [$start, $end]) {
			if ($start === $end) {
				$writer->writeBool(false);
				$writer->writeBits(self::encodeInt($start - $prev));
				$prev = $start;
			} else {
				$writer->writeBool(true);
				$writer->writeBits(self::encodeInt($start - $prev));
				$writer->writeBits(self::encodeInt($end - $start));
				$prev = $end;
			}
		}

		return $writer->getBitString();
	}

	/**
	 * @return list<int>
	 */
	public static function decodeRange(BitReader $reader): array
	{
		$rangeCount = $reader->readInt(12);
		$ids = [];
		$prev = 0;
		for ($i = 0; $i < $rangeCount; ++$i) {
			$isRange = $reader->readBool();
			if (!$isRange) {
				$val = $prev + self::decodeInt($reader);
				$ids[] = $val;
				$prev = $val;
			} else {
				$start = $prev + self::decodeInt($reader);
				$end = $start + self::decodeInt($reader);
				for ($v = $start; $v <= $end; ++$v) {
					$ids[] = $v;
				}
				$prev = $end;
			}
		}

		return $ids;
	}
}
