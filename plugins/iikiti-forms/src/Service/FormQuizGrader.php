<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

/**
 * Server-side quiz grading and answer-key stripping for `/bootstrap`.
 */
final readonly class FormQuizGrader
{
	/**
	 * Removes server-only quiz answer keys and point weights before sending schema to public clients.
	 *
	 * @param list<array<string,mixed>> $schema
	 *
	 * @return list<array<string,mixed>>
	 */
	public function stripAnswerKeys(array $schema): array
	{
		$sanitized = [];
		foreach ($schema as $field) {
			unset($field['correctAnswer'], $field['correctAnswers'], $field['points'], $field['scoring']);
			if (is_array($field['options'] ?? null)) {
				$cleanOpts = [];
				foreach ($field['options'] as $opt) {
					if (is_array($opt)) {
						unset($opt['correct'], $opt['points']);
						$cleanOpts[] = $opt;
					}
				}
				$field['options'] = $cleanOpts;
			}
			$sanitized[] = $field;
		}

		return $sanitized;
	}

	/**
	 * @param list<array<string,mixed>> $schema
	 * @param array<string,mixed>       $payload
	 * @param array<string,mixed>       $typeConfig
	 *
	 * @return array{score:float,maxScore:float,percentage:float,passed:bool,breakdown:list<array<string,mixed>>}
	 */
	public function grade(array $schema, array $payload, array $typeConfig): array
	{
		$score = 0.0;
		$maxScore = 0.0;
		$breakdown = [];

		foreach ($schema as $field) {
			$name = is_string($field['name'] ?? null) ? $field['name'] : '';
			if ('' === $name || !isset($field['correctAnswer'])) {
				continue;
			}
			$points = is_numeric($field['points'] ?? null) ? (float) $field['points'] : 1.0;
			$maxScore += $points;
			$expected = (string) $field['correctAnswer'];
			$actual = is_scalar($payload[$name] ?? null) ? trim((string) $payload[$name]) : '';
			$correct = strtolower($actual) === strtolower(trim($expected));
			if ($correct) {
				$score += $points;
			}
			$breakdown[] = [
				'field' => $name,
				'correct' => $correct,
				'earned' => $correct ? $points : 0.0,
				'possible' => $points,
			];
		}

		$percentage = $maxScore > 0.0 ? round(($score / $maxScore) * 100, 2) : 0.0;
		$passThreshold = is_numeric($typeConfig['passThreshold'] ?? null) ? (float) $typeConfig['passThreshold'] : 70.0;

		return [
			'score' => $score,
			'maxScore' => $maxScore,
			'percentage' => $percentage,
			'passed' => $percentage >= $passThreshold,
			'breakdown' => $breakdown,
		];
	}
}
