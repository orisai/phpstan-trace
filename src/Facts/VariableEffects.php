<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use function array_key_first;
use function array_key_last;
use function array_slice;
use function spl_object_id;

// The effects of a body on its local variables in evaluation order (the syntax tier: no scope), computed once per body
// node and kept on it, so they live as long as the parsed file. The entry (point 0) binds the parameters and what a
// closure or an arrow function captures; a closure or an arrow function inside the body is a body of its own.
final class VariableEffects
{

	private const ATTRIBUTE = 'orisaiTraceVariableEffects';

	private static int $computed = 0;

	/** @var ClassMethod|Function_|Closure|ArrowFunction */
	private $node;

	/** @var list<Point> */
	private array $points;

	/** @var list<VariableEffect> */
	private array $effects;

	/** @var array<int, array{int, int, int, int}> */
	private array $ranges;

	/** @var list<array{Closure|ArrowFunction, bool}> */
	private array $closureNodes;

	/** @var list<list<VariableEffect>>|null */
	private ?array $byPoint = null;

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 * @param list<Point> $points
	 * @param list<VariableEffect> $effects
	 * @param array<int, array{int, int, int, int}> $ranges
	 * @param list<array{Closure|ArrowFunction, bool}> $closureNodes
	 */
	public function __construct($node, array $points, array $effects, array $ranges, array $closureNodes)
	{
		$this->node = $node;
		$this->points = $points;
		$this->effects = $effects;
		$this->ranges = $ranges;
		$this->closureNodes = $closureNodes;
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	public static function of($node): self
	{
		$known = $node->getAttribute(self::ATTRIBUTE);
		if ($known instanceof self && $known->node === $node) {
			return $known;
		}

		self::$computed++;
		$effects = VariableEffectsBuilder::build($node);
		$node->setAttribute(self::ATTRIBUTE, $effects);

		return $effects;
	}

	public static function computed(): int
	{
		return self::$computed;
	}

	/**
	 * @return ClassMethod|Function_|Closure|ArrowFunction
	 */
	public function getNode()
	{
		return $this->node;
	}

	/**
	 * @return list<Point>
	 */
	public function points(): array
	{
		return $this->points;
	}

	public function pointOf(Node $node): ?Point
	{
		foreach ($this->points as $point) {
			if ($point->getNode() === $node) {
				return $point;
			}
		}

		return null;
	}

	/**
	 * @return list<VariableEffect>
	 */
	public function effects(): array
	{
		return $this->effects;
	}

	/**
	 * @return list<VariableEffect>
	 */
	public function effectsAt(Point $point): array
	{
		if ($this->byPoint === null) {
			$this->byPoint = [];
			foreach ($this->points as $known) {
				$this->byPoint[$known->getId()] = [];
			}

			foreach ($this->effects as $effect) {
				$this->byPoint[$effect->getPoint()->getId()][] = $effect;
			}
		}

		return ($this->points[$point->getId()] ?? null) === $point ? $this->byPoint[$point->getId()] : [];
	}

	// The effects naming the variable and those on every variable or on one named at run time.

	/**
	 * @return list<VariableEffect>
	 */
	public function effectsOn(string $name): array
	{
		$effects = [];
		foreach ($this->effects as $effect) {
			if ($effect->getName() === $name || $effect->getName() === null) {
				$effects[] = $effect;
			}
		}

		return $effects;
	}

	// The effects of consecutive statements of the body, in the order they are given.

	/**
	 * @param array<Stmt> $stmts
	 * @return list<VariableEffect>
	 */
	public function effectsIn(array $stmts): array
	{
		if ($stmts === []) {
			return [];
		}

		$first = $this->ranges[spl_object_id($stmts[array_key_first($stmts)])] ?? null;
		$last = $this->ranges[spl_object_id($stmts[array_key_last($stmts)])] ?? null;
		if ($first === null || $last === null) {
			return [];
		}

		return array_slice($this->effects, $first[0], $last[1] - $first[0]);
	}

	/**
	 * @return list<self>
	 */
	public function closures(): array
	{
		$closures = [];
		foreach ($this->closureNodes as [$closure]) {
			$closures[] = self::of($closure);
		}

		return $closures;
	}

	// The closures and arrow functions created while computing a place the statements write (`$a[fn () => 1] = 2`).

	/**
	 * @param array<Stmt> $stmts
	 * @return list<self>
	 */
	public function closuresInWrittenPlaces(array $stmts): array
	{
		if ($stmts === []) {
			return [];
		}

		$first = $this->ranges[spl_object_id($stmts[array_key_first($stmts)])] ?? null;
		$last = $this->ranges[spl_object_id($stmts[array_key_last($stmts)])] ?? null;
		if ($first === null || $last === null) {
			return [];
		}

		$closures = [];
		for ($index = $first[2]; $index < $last[3]; $index++) {
			if ($this->closureNodes[$index][1]) {
				$closures[] = self::of($this->closureNodes[$index][0]);
			}
		}

		return $closures;
	}

}
