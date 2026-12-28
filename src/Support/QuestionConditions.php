<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

/**
 * What decided which questions were cut while a value was computed (OpenQuestions::lastConditions()).
 */
final class QuestionConditions
{

	/** @var array<string, bool> */
	private array $cut;

	/** @var array<string, bool> */
	private array $guards;

	/** @var array<string, bool> */
	private array $asked;

	private int $cycles;

	private ?int $generation;

	/**
	 * @param array<string, bool> $cut the questions read, true for each cut around the value
	 * @param array<string, bool> $guards the guards read with no question in between, true for each cut around the value
	 * @param array<string, bool> $asked true for each asked, which closes a cycle, false for one only looked at
	 * @param int|null $generation the only one a value provisional for a cycle is valid in
	 */
	public function __construct(array $cut, array $guards, array $asked, int $cycles, ?int $generation)
	{
		$this->cut = $cut;
		$this->guards = $guards;
		$this->asked = $asked;
		$this->cycles = $cycles;
		$this->generation = $generation;
	}

	/**
	 * @return array<string, bool>
	 */
	public function getCut(): array
	{
		return $this->cut;
	}

	/**
	 * @return array<string, bool>
	 */
	public function getGuards(): array
	{
		return $this->guards;
	}

	public function isAsked(string $key): bool
	{
		return $this->asked[$key] ?? false;
	}

	public function getCycles(): int
	{
		return $this->cycles;
	}

	public function getGeneration(): ?int
	{
		return $this->generation;
	}

}
