<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use function count;
use function in_array;
use function strtolower;

// What the class hierarchy index knows of one class: where it is declared, the classes declared to extend it (production
// code and test code apart), its test doubles, and what makes the index incomplete for every class (eval, a
// class_alias() of names it cannot read, a test double of a class it cannot read).
/**
 * @phpstan-type Subclass array{name: string, kind: string, abstract: bool, file: string, line: int, conditional: bool, methods: list<string>, constants: list<string>, foreignTraits: list<string>, constructor: bool|null}
 */
final class HierarchyAnswer
{

	/** @var list<string> */
	private array $files;

	/** @var list<Subclass> */
	private array $production;

	/** @var list<Subclass> */
	private array $tests;

	/** @var list<array{string, string, int, bool}> */
	private array $doubles;

	/** @var list<array{string, string, int}> */
	private array $unknownDoubles;

	/** @var list<array{string, int}> */
	private array $evals;

	/** @var list<array{string, int}> */
	private array $unknownAliases;

	private bool $withTests;

	private string $digest;

	/**
	 * @param list<string> $files
	 * @param list<Subclass> $production
	 * @param list<Subclass> $tests
	 * @param list<array{string, string, int, bool}> $doubles
	 * @param list<array{string, string, int}> $unknownDoubles
	 * @param list<array{string, int}> $evals
	 * @param list<array{string, int}> $unknownAliases
	 */
	public function __construct(
		array $files,
		array $production,
		array $tests,
		array $doubles,
		array $unknownDoubles,
		array $evals,
		array $unknownAliases,
		bool $withTests,
		string $digest
	)
	{
		$this->files = $files;
		$this->production = $production;
		$this->tests = $tests;
		$this->doubles = $doubles;
		$this->unknownDoubles = $unknownDoubles;
		$this->evals = $evals;
		$this->unknownAliases = $unknownAliases;
		$this->withTests = $withTests;
		$this->digest = $digest;
	}

	// The files declaring the class (one entry per declaration).

	/**
	 * @return list<string>
	 */
	public function getFiles(): array
	{
		return $this->files;
	}

	// Whether the index is complete for any class: no eval and no class_alias() of names it cannot read.
	public function isComplete(): bool
	{
		return $this->evals === [] && $this->unknownAliases === [];
	}

	/**
	 * @return list<Subclass>
	 */
	public function getProductionSubclasses(): array
	{
		return $this->production;
	}

	// Subclasses declared in test code: hand-written test doubles.

	/**
	 * @return list<Subclass>
	 */
	public function getTestSubclasses(): array
	{
		return $this->tests;
	}

	// Generated test doubles of the class or of one of its subclasses: file, API, line, whether in test code.

	/**
	 * @return list<array{string, string, int, bool}>
	 */
	public function getDoubles(): array
	{
		return $this->doubles;
	}

	/**
	 * @return list<array{string, string, int}>
	 */
	public function getUnknownDoubles(): array
	{
		return $this->unknownDoubles;
	}

	// The subclasses the answer counts: production ones, and the test-declared ones when it counts test code.

	/**
	 * @return list<Subclass>
	 */
	public function getSubclasses(): array
	{
		if (!$this->withTests) {
			return $this->production;
		}

		$all = $this->production;
		foreach ($this->tests as $subclass) {
			$all[] = $subclass;
		}

		return $all;
	}

	// The counted subclasses declaring the method, or using a trait the index does not know (which may declare it).

	/**
	 * @return list<Subclass>
	 */
	public function getOverriders(string $method): array
	{
		$lower = strtolower($method);
		$overriders = [];
		foreach ($this->getSubclasses() as $subclass) {
			if (in_array($lower, $subclass['methods'], true) || $subclass['foreignTraits'] !== []) {
				$overriders[] = $subclass;
			}
		}

		return $overriders;
	}

	// The counted subclasses declaring the constant, or using a trait the index does not know (which may declare it).

	/**
	 * @return list<Subclass>
	 */
	public function getRedeclarers(string $constant): array
	{
		$redeclarers = [];
		foreach ($this->getSubclasses() as $subclass) {
			if (in_array($constant, $subclass['constants'], true) || $subclass['foreignTraits'] !== []) {
				$redeclarers[] = $subclass;
			}
		}

		return $redeclarers;
	}

	// Whether the answer counts test code: test-declared subclasses and generated doubles.
	public function countsTests(): bool
	{
		return $this->withTests;
	}

	public function isDeclaredOnce(): bool
	{
		return count($this->files) === 1;
	}

	// Changes whenever anything the answer reports changes.
	public function getDigest(): string
	{
		return $this->digest;
	}

}
