<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function explode;
use function in_array;

/**
 * The in-process memo of values computed in frames of the open questions, holding no value that depends on which
 * question ran first.
 */
final class QuestionMemo
{

	private OpenQuestions $questions;

	/**
	 * The value, the questions consulted, why it is provisional and its conditions, null where no question was cut beneath.
	 *
	 * @var array<string, list<array{mixed, array<string, bool>, list<string>, QuestionConditions|null}>>
	 */
	private array $entries = [];

	public function __construct(OpenQuestions $questions)
	{
		$this->questions = $questions;
	}

	/**
	 * @return array{bool, mixed}
	 */
	public function take(string $key): array
	{
		foreach ($this->entries[$key] ?? [] as [$value, $consulted, $taint, $conditions]) {
			if ($conditions === null ? !$this->questions->areCutAs($consulted) : !$this->questions->holds(
				$conditions,
			)) {
				continue;
			}

			if ($conditions !== null) {
				$this->questions->assume($conditions);
			}

			foreach ($consulted as $question => $_) {
				$this->questions->ask($question);
			}

			$this->questions->taint($taint);

			return [true, $value];
		}

		return [false, null];
	}

	/**
	 * @template T
	 * @param callable(): T $compute
	 * @return T
	 */
	public function remember(string $key, callable $compute)
	{
		return $this->questions->settling(fn (): array => $this->rememberOnce($key, $compute));
	}

	/**
	 * @template T
	 * @param callable(): T $compute
	 * @return array{T, bool}
	 */
	private function rememberOnce(string $key, callable $compute): array
	{
		[$found, $value] = $this->take($key);
		if ($found) {
			return [$value, false];
		}

		$this->questions->enter("\0memo\0" . $key, false);
		$this->questions->computing('memo ' . explode("\0", $key . "\0\0")[1]);
		try {
			$value = $compute();
		} finally {
			[$settled, $consulted] = $this->questions->leave();
		}

		$taint = $this->questions->lastTaint();
		foreach ($this->questions->lastCut() as $question) {
			$consulted[$question] = true;
		}

		$conditions = $this->questions->lastConditions();
		if ($taint === [] && !in_array(true, $consulted, true)) {
			$this->entries[$key][] = [$value, $consulted, [], null];
		} elseif ($conditions !== null) {
			$this->entries[$key][] = [$value, $consulted, $taint, $conditions];
		}

		return [$value, !$settled];
	}

}
