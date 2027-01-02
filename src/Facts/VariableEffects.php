<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\NodeFinder;
use function array_key_exists;
use function array_key_first;
use function array_key_last;
use function array_slice;
use function array_values;
use function in_array;
use function is_array;
use function ksort;
use function ltrim;
use function spl_object_id;
use function strtolower;

/**
 * The effects of a body on its local variables in evaluation order (the syntax tier), computed once per body node and
 * PHP version and kept on the node. The entry (point 0) binds the parameters and a closure's captures.
 */
final class VariableEffects
{

	private const ATTRIBUTE = 'orisaiTraceVariableEffects';

	private const BODY_ATTRIBUTE = 'orisaiTraceBodyEffects';

	private const STATEMENTS_ATTRIBUTE = 'orisaiTraceStatementsBody';

	public const STATEMENTS_NAME = '{main}';

	private static int $computed = 0;

	/** @var ClassMethod|Function_|Closure|ArrowFunction|PropertyHook */
	private $node;

	private ?int $phpVersionId;

	/** @var list<Point> */
	private array $points;

	/** @var list<VariableEffect> */
	private array $effects;

	/** @var array<int, array{int, int, int, int}> */
	private array $ranges;

	/** @var list<array{Closure|ArrowFunction, bool}> */
	private array $closureNodes;

	/** @var list<VariableEffect> */
	private array $annotations;

	/** @var list<VariableEffect> */
	private array $globals;

	/** @var list<Declaration> */
	private array $declarations;

	/** @var list<Call> */
	private array $calls;

	/** @var array<int, Call>|null */
	private ?array $callsByNode = null;

	/**
	 * @var array{
	 *     blocks: list<list<int>>,
	 *     successors: list<list<int>>,
	 *     throws: array<int, int>,
	 *     entries: array<int, int>,
	 *     exits: array<int, int>,
	 *     happens: array<int, list<int>>,
	 *     definite: array<int, true>,
	 *     stops: list<array{string, Node, int, int}>,
	 *     operations: list<Node>,
	 *     operationOrder: list<int>,
	 *     arguments: array<int, array{CallLike, int}>,
	 *     conditions: array<int, array{Node, string, list<array{int, int, bool}>, Node|null}>,
	 *     loops: array<int, array{Node, int, int, int, int, int, int}>,
	 *     tryRegions: list<array{list<array{int, list<string>}>, int|null, int|null, array{int, string}|null}>,
	 *     operationTries: array<int, array{int, string}>,
	 *     open: bool
	 * }
	 */
	private array $flowData;

	private ?ControlFlow $flow = null;

	private ?ScopeFacts $scope = null;

	/** @var array{statements: list<array{Stmt, int|null, Node, string, int}>, statementOf: array<int, int>} */
	private array $structureData;

	private ?Structure $structure = null;

	/** @var array<int, array{Assumptions|null, ObjectFacts}> */
	private array $objects = [];

	/** @var array<int, array{Assumptions, ControlFlow}> */
	private array $terminatedFlows = [];

	/** @var list<list<VariableEffect>>|null */
	private ?array $byPoint = null;

	/**
	 * @var array{array<string, array<int, VariableEffect>>, array<int, VariableEffect>}|null by the variable's name, and
	 *     those on every variable or on one named at run time
	 */
	private ?array $byName = null;

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction|PropertyHook $node
	 * @param list<Point> $points
	 * @param list<VariableEffect> $effects
	 * @param array<int, array{int, int, int, int}> $ranges
	 * @param list<array{Closure|ArrowFunction, bool}> $closureNodes
	 * @param list<VariableEffect> $annotations
	 * @param list<VariableEffect> $globals
	 * @param list<Declaration> $declarations
	 * @param list<Call> $calls
	 * @param array{
	 *     blocks: list<list<int>>,
	 *     successors: list<list<int>>,
	 *     throws: array<int, int>,
	 *     entries: array<int, int>,
	 *     exits: array<int, int>,
	 *     happens: array<int, list<int>>,
	 *     definite: array<int, true>,
	 *     stops: list<array{string, Node, int, int}>,
	 *     operations: list<Node>,
	 *     operationOrder: list<int>,
	 *     arguments: array<int, array{CallLike, int}>,
	 *     conditions: array<int, array{Node, string, list<array{int, int, bool}>, Node|null}>,
	 *     loops: array<int, array{Node, int, int, int, int, int, int}>,
	 *     tryRegions: list<array{list<array{int, list<string>}>, int|null, int|null, array{int, string}|null}>,
	 *     operationTries: array<int, array{int, string}>,
	 *     open: bool
	 * } $flow
	 * @param array{statements?: list<array{Stmt, int|null, Node, string, int}>, statementOf?: array<int, int>} $structure
	 */
	public function __construct(
		$node,
		?int $phpVersionId,
		array $points,
		array $effects,
		array $ranges,
		array $closureNodes,
		array $annotations,
		array $globals,
		array $declarations,
		array $calls,
		array $flow,
		array $structure = []
	)
	{
		$this->structureData = [
			'statements' => $structure['statements'] ?? [],
			'statementOf' => $structure['statementOf'] ?? [],
		];
		$this->node = $node;
		$this->phpVersionId = $phpVersionId;
		$this->points = $points;
		$this->effects = $effects;
		$this->ranges = $ranges;
		$this->closureNodes = $closureNodes;
		$this->annotations = $annotations;
		$this->globals = $globals;
		$this->declarations = $declarations;
		$this->calls = $calls;
		$this->flowData = $flow;
	}

	/**
	 * The facts of one body: a shallow clone of a method (PHPStan analyses a trait method as one, per using class)
	 * shares its statements and gets the facts of the node they were built for.
	 *
	 * @param ClassMethod|Function_|Closure|ArrowFunction|PropertyHook $node
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format); null when unknown: an effect
	 *     depending on it (`assert('…')` below PHP 8) is possible
	 */
	public static function of($node, ?int $phpVersionId = null): self
	{
		$key = $phpVersionId ?? 0;
		$known = $node->getAttribute(self::ATTRIBUTE);
		if (
			is_array($known)
			&& ($known[$key] ?? null) instanceof self
			&& self::sameBody($known[$key]->node, $node)
		) {
			return $known[$key];
		}

		$first = $node instanceof ClassMethod ? $node->stmts[0] ?? null : null;
		$shared = $first !== null ? $first->getAttribute(self::BODY_ATTRIBUTE) : null;
		if (
			is_array($shared)
			&& ($shared[$key] ?? null) instanceof self
			&& self::sameBody($shared[$key]->node, $node)
		) {
			return $shared[$key];
		}

		self::$computed++;
		$effects = VariableEffectsBuilder::build($node, $phpVersionId);
		$node->setAttribute(self::ATTRIBUTE, [$key => $effects] + (is_array($known) ? $known : []));
		if ($first !== null) {
			$first->setAttribute(self::BODY_ATTRIBUTE, [$key => $effects] + (is_array($shared) ? $shared : []));
		}

		return $effects;
	}

	/**
	 * The facts of statements no function-like holds (a file's top level), as the body of a function named `{main}`
	 * holding exactly them: one per list and PHP version, kept on its first statement.
	 *
	 * @param array<Stmt> $stmts
	 * @param int|null $phpVersionId as for of()
	 */
	public static function ofStatements(array $stmts, ?int $phpVersionId = null): self
	{
		$stmts = array_values($stmts);
		$first = $stmts[0] ?? null;
		$known = $first !== null ? $first->getAttribute(self::STATEMENTS_ATTRIBUTE) : null;
		foreach (is_array($known) ? $known : [] as $main) {
			if ($main instanceof Function_ && $main->stmts === $stmts) {
				return self::of($main, $phpVersionId);
			}
		}

		$main = new Function_(new Identifier(self::STATEMENTS_NAME), ['stmts' => $stmts]);
		if ($first !== null) {
			$first->setAttribute(self::STATEMENTS_ATTRIBUTE, [...(is_array($known) ? $known : []), $main]);
		}

		return self::of($main, $phpVersionId);
	}

	/**
	 * Drops the facts kept on the nodes of the trees, which lead back to them: a tree dropped without it stays in memory
	 * where the cycle collector is off, as in PHPStan. Facts held elsewhere stay whole; of() computes them again.
	 *
	 * @param array<Node> $nodes
	 */
	public static function forget(array $nodes): void
	{
		$mains = [];
		(new NodeFinder())->find($nodes, static function (Node $node) use (&$mains): bool {
			$statements = $node->getAttribute(self::STATEMENTS_ATTRIBUTE);
			foreach (is_array($statements) ? $statements : [] as $main) {
				$mains[] = $main;
			}

			self::unkeep($node);

			return false;
		});
		foreach ($mains as $main) {
			if ($main instanceof Node) {
				self::unkeep($main);
			}
		}
	}

	private static function unkeep(Node $node): void
	{
		$attributes = $node->getAttributes();
		if (
			array_key_exists(self::ATTRIBUTE, $attributes)
			|| array_key_exists(self::BODY_ATTRIBUTE, $attributes)
			|| array_key_exists(self::STATEMENTS_ATTRIBUTE, $attributes)
		) {
			unset($attributes[self::ATTRIBUTE], $attributes[self::BODY_ATTRIBUTE], $attributes[self::STATEMENTS_ATTRIBUTE]);
			$node->setAttributes($attributes);
		}
	}

	/** Whether two function-like nodes are one body: the same node, or a shallow clone of a method sharing its statements. */
	public static function sameBody(Node $one, Node $other): bool
	{
		return $one === $other
			|| (
				$one instanceof ClassMethod
				&& $other instanceof ClassMethod
				&& $one->stmts !== null
				&& $one->stmts !== []
				&& $one->stmts === $other->stmts
				&& $one->getStartFilePos() === $other->getStartFilePos()
			);
	}

	public static function computed(): int
	{
		return self::$computed;
	}

	/**
	 * @return ClassMethod|Function_|Closure|ArrowFunction|PropertyHook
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

	/**
	 * The effects naming the variable and those on every variable or on one named at run time.
	 *
	 * @return list<VariableEffect>
	 */
	public function effectsOn(string $name): array
	{
		if ($this->byName === null) {
			$this->byName = [[], []];
			foreach ($this->effects as $index => $effect) {
				$effectName = $effect->getName();
				if ($effectName === null) {
					$this->byName[1][$index] = $effect;
				} else {
					$this->byName[0][$effectName][$index] = $effect;
				}
			}
		}

		$effects = $this->byName[0][$name] ?? [];
		if ($effects === []) {
			return array_values($this->byName[1]);
		}

		if ($this->byName[1] !== []) {
			$effects += $this->byName[1];
			ksort($effects);
		}

		return array_values($effects);
	}

	/**
	 * The effects of consecutive statements of the body, in the order they are given.
	 *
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
	 * The order the body runs its effects in: reaching writes, what reaches what, what changes between, how it ends.
	 *
	 * @param Assumptions|null $assumptions an operation they state as terminating (CallEffect::terminating(): a call,
	 *     `new`, a clone, an include, an eval) ends its path there, throwing the stated class to the catches around it
	 */
	public function flow(?Assumptions $assumptions = null): ControlFlow
	{
		$terminations = $assumptions !== null ? $this->terminations($assumptions) : [];
		if ($terminations === []) {
			return $this->flow ??= new ControlFlow($this->node, $this->effects, $this->flowData);
		}

		$key = spl_object_id($assumptions);
		$known = $this->terminatedFlows[$key] ?? null;
		if ($known !== null && $known[0] === $assumptions) {
			return $known[1];
		}

		$flow = new ControlFlow($this->node, $this->effects, $this->flowData, [], $terminations);
		$this->terminatedFlows[$key] = [$assumptions, $flow];

		return $flow;
	}

	/**
	 * @return list<array{Node, string, int, string|null, list<int>|null, list<array{int, int}>}> the operation, the
	 *     kind of its stopping point, how surely a catch of the body takes it, the one class it throws, the blocks its
	 *     path continues in (null: the body's exit, and every catch around through the throw edge of its block), the
	 *     edges it adds (from the end of a finally block it runs on to where it goes on)
	 *
	 * @internal
	 */
	public function terminations(Assumptions $assumptions, ?CatchResolver $catches = null): array
	{
		$terminations = [];
		foreach ($assumptions->calls() as $operation) {
			$effect = $assumptions->callEffectAt($operation);
			if ($effect === null || !$effect->terminates() || !$this->structure()->knows($operation)) {
				continue;
			}

			$thrown = $effect->getThrows();
			if ($effect->decidesCatches()) {
				$classes = $effect->getThrownClasses();
				[$caught, $targets, $edges] = $this->route(
					$operation,
					$classes,
					$effect->mayExit(),
					$assumptions->catchResolver() ?? $catches,
				);
				if ($classes === []) {
					$kind = StoppingPoint::EXIT;
				} elseif ($effect->mayExit()) {
					$kind = StoppingPoint::NEVER_CALL;
				} else {
					$kind = StoppingPoint::THROW;
				}

				$terminations[] = [$operation, $kind, $caught, $thrown, $targets, $edges];

				continue;
			}

			$terminations[] = [
				$operation,
				$thrown !== null ? StoppingPoint::THROW : StoppingPoint::NEVER_CALL,
				$this->caught($operation, $thrown),
				$thrown,
				null,
				[],
			];
		}

		return $terminations;
	}

	/**
	 * A call the scope says never returns: it exits (no catch, no finally block) or throws an exception of any class.
	 *
	 * @return array{Node, string, int, null, list<int>, list<array{int, int}>}
	 *
	 * @internal
	 */
	public function neverReturning(Node $call): array
	{
		[$caught, $targets, $edges] = $this->route($call, null, true, null);

		return [$call, StoppingPoint::NEVER_CALL, $caught, null, $targets, $edges];
	}

	/**
	 * Where an operation throwing the classes goes: the catches around it each class may be taken by, until every class
	 * is surely taken, through the finally blocks on the way; the body's exit when a class may leave or it may exit.
	 *
	 * @param list<ThrownClass>|null $classes null: any; empty: none, it exits
	 * @param bool $mayExit it may exit, which runs no finally block
	 * @return array{int, list<int>, list<array{int, int}>} how surely a catch of the body takes it, the blocks it goes
	 *     to, the edges from the ends of the finally blocks it runs
	 */
	private function route(Node $operation, ?array $classes, bool $mayExit, ?CatchResolver $catches): array
	{
		$index = null;
		foreach ($this->flowData['operations'] as $known => $node) {
			if ($node === $operation) {
				$index = $known;

				break;
			}
		}

		$remaining = null;
		if ($classes !== null) {
			$remaining = [];
			foreach ($classes as $class) {
				$remaining[strtolower($class->getName())] = $class;
			}
		}

		$targets = $mayExit ? [ControlFlow::EXIT] : [];
		$edges = [];
		$from = null;
		$reached = false;
		$at = $index !== null ? $this->flowData['operationTries'][$index] ?? null : null;
		while ($at !== null && $remaining !== []) {
			[$region, $phase] = $at;
			[$tryCatches, $finally, $finallyEnd, $outer] = $this->flowData['tryRegions'][$region];
			if ($phase === 'try') {
				foreach ($tryCatches as [$entry, $types]) {
					$tier = Tier::NEVER;
					if ($remaining === null) {
						$tier = self::anyCaught($types);
					} else {
						foreach ($remaining as $key => $class) {
							$taken = self::catchTier($class, $types, $catches);
							$tier = $taken > $tier ? $taken : $tier;
							if ($taken === Tier::CERTAIN) {
								unset($remaining[$key]);
							}
						}
					}

					if ($tier === Tier::NEVER) {
						continue;
					}

					$reached = true;
					self::go($from, $entry, $targets, $edges);
					if ($tier === Tier::CERTAIN && $remaining === null) {
						$remaining = [];
					}

					if ($remaining === []) {
						break;
					}
				}
			}

			if ($remaining !== [] && $phase !== 'finally' && $finally !== null) {
				self::go($from, $finally, $targets, $edges);
				if ($finallyEnd === null) {
					$remaining = [];

					break;
				}

				$from = $finallyEnd;
			}

			$at = $outer;
		}

		if ($remaining !== []) {
			self::go($from, ControlFlow::EXIT, $targets, $edges);
		}

		if (!$reached || ($classes === [])) {
			$caught = Tier::NEVER;
		} elseif ($remaining === [] && !$mayExit) {
			$caught = Tier::CERTAIN;
		} else {
			$caught = Tier::POSSIBLE;
		}

		return [$caught, $targets, $edges];
	}

	/**
	 * @param list<int> $targets
	 * @param list<array{int, int}> $edges
	 */
	private static function go(?int $from, int $to, array &$targets, array &$edges): void
	{
		if ($from === null) {
			if (!in_array($to, $targets, true)) {
				$targets[] = $to;
			}
		} elseif (!in_array([$from, $to], $edges, true)) {
			$edges[] = [$from, $to];
		}
	}

	/**
	 * @param list<string> $types
	 */
	private static function anyCaught(array $types): int
	{
		return in_array('throwable', $types, true) ? Tier::CERTAIN : Tier::POSSIBLE;
	}

	/**
	 * @param list<string> $types
	 */
	private static function catchTier(ThrownClass $class, array $types, ?CatchResolver $catches): int
	{
		$tier = Tier::NEVER;
		foreach ($types as $type) {
			$taken = $catches !== null
				? $catches->catches($class, $type)
				: ($type === 'throwable' || $type === strtolower($class->getName()) ? Tier::CERTAIN : Tier::POSSIBLE);
			if ($taken === Tier::CERTAIN) {
				return Tier::CERTAIN;
			}

			$tier = $taken > $tier ? $taken : $tier;
		}

		return $tier;
	}

	/**
	 * How surely a catch of the body takes what the node throws: by the class's name, as a throw at the syntax tier;
	 * without a class it may exit, so not even a Throwable catch takes it surely.
	 */
	private function caught(Node $node, ?string $class): int
	{
		$class = $class !== null ? strtolower($class) : null;
		$caught = Tier::NEVER;
		foreach ($this->structure()->chainOf($node) as $position) {
			$try = $position->getOwner();
			if (!$try instanceof TryCatch || $position->getList() !== 'stmts') {
				continue;
			}

			foreach ($try->catches as $catch) {
				foreach ($catch->types as $type) {
					$resolved = $type->getAttribute('resolvedName');
					$name = strtolower(
						ltrim($resolved instanceof Name ? $resolved->toString() : $type->toString(), '\\'),
					);
					if (($name === 'throwable' && $class !== null) || $name === $class) {
						$caught = Tier::CERTAIN;
					}
				}

				$caught = $caught === Tier::NEVER ? Tier::POSSIBLE : $caught;
			}
		}

		return $caught;
	}

	/**
	 * The statements holding each node the body evaluates: the lists and indexes from the body to it, the loops and
	 * tries around it.
	 */
	public function structure(): Structure
	{
		return $this->structure ??= new Structure(
			$this->node,
			$this->structureData['statements'],
			$this->structureData['statementOf'],
			$this->declarations,
		);
	}

	/**
	 * The objects the body names at the syntax tier: what each place may hold where, aliases, what modifies them,
	 * escapes, copies. The scope tier's: scope()->objects().
	 *
	 * @param Assumptions|null $assumptions what a domain says its calls do (Assumptions::withCall()) replaces the
	 *     core's defaults
	 */
	public function objects(?Assumptions $assumptions = null): ObjectFacts
	{
		$key = $assumptions !== null ? spl_object_id($assumptions) : 0;
		$known = $this->objects[$key] ?? null;
		if ($known !== null && $known[0] === $assumptions) {
			return $known[1];
		}

		$objects = ObjectFlow::build($this, $this->flow($assumptions), $this->effects, $assumptions, null);
		$this->objects[$key] = [$assumptions, $objects];

		return $objects;
	}

	/** The scope tier of these facts: what a PHPStan walk feeds (ScopeFeed) and the answers with it. */
	public function scope(): ScopeFacts
	{
		return $this->scope ??= new ScopeFacts($this);
	}

	/**
	 * @return array<int, array{CallLike, int}> effect => the call and the position of the argument it is of
	 *
	 * @internal
	 */
	public function argumentEffects(): array
	{
		return $this->flowData['arguments'];
	}

	/**
	 * @return array{string, Node|null}|null how the scope decides the condition (VariableEffectsBuilder::CONDITION_*)
	 *     and the subject it is compared to; null when it is no condition of the body
	 *
	 * @internal
	 */
	public function conditionOf(Node $node): ?array
	{
		$known = $this->flowData['conditions'][spl_object_id($node)] ?? null;

		return $known !== null && $known[0] === $node ? [$known[1], $known[3]] : null;
	}

	/**
	 * @internal
	 */
	public function decidesLoop(Node $node): bool
	{
		$known = $this->flowData['loops'][spl_object_id($node)] ?? null;

		return $known !== null && $known[0] === $node;
	}

	/**
	 * @param list<VariableEffect> $effects
	 * @param array{defining?: array<int, true>, conditions?: array<int, int>, loops?: array<int, int>} $scope
	 * @param list<array{Node, string, int, string|null, list<int>|null, list<array{int, int}>}> $terminations
	 *
	 * @internal
	 */
	public function scopedFlow(
		array $effects,
		array $scope = [],
		array $terminations = []
	): ControlFlow
	{
		return new ControlFlow($this->node, $effects, $this->flowData, $scope, $terminations);
	}

	/**
	 * The PHPDoc tags naming a variable (`@var T $x`, `@phpstan-var`) on any node the body evaluates, in evaluation order,
	 * at the point of the node carrying the comment, of several in one comment the one PHPStan takes: no read or write.
	 *
	 * @return list<VariableEffect>
	 */
	public function annotations(): array
	{
		return $this->annotations;
	}

	/**
	 * The effects of the body on variables of the global scope: through `$GLOBALS` and by `global`.
	 *
	 * @return list<VariableEffect>
	 */
	public function globals(): array
	{
		return $this->globals;
	}

	/**
	 * The function-likes declared in the body, in order, without the bodies nested in them; nothing is computed.
	 *
	 * @return list<Declaration>
	 */
	public function declarations(): array
	{
		return $this->declarations;
	}

	/**
	 * The function-likes of the body holding the span of file positions, outermost first, through the declarations of
	 * each (a method of a class the body declares, then a closure of it); computes the facts of each.
	 *
	 * @return list<Declaration>
	 */
	public function declarationsAt(int $start, int $end): array
	{
		foreach ($this->declarations as $declaration) {
			$node = $declaration->getNode();
			if ($node->getStartFilePos() <= $start && $node->getEndFilePos() >= $end) {
				return [$declaration, ...$declaration->effects()->declarationsAt($start, $end)];
			}
		}

		return [];
	}

	/**
	 * The call sites of the body (functions, methods, static methods, `new`), in the order the calls run; those of the
	 * function-likes it declares are theirs.
	 *
	 * @return list<Call>
	 */
	public function calls(): array
	{
		return $this->calls;
	}

	/** The call site of a call node of the body; null for a node it does not hold. */
	public function callOf(CallLike $node): ?Call
	{
		if ($this->callsByNode === null) {
			$this->callsByNode = [];
			foreach ($this->calls as $call) {
				$this->callsByNode[spl_object_id($call->getNode())] = $call;
			}
		}

		$call = $this->callsByNode[spl_object_id($node)] ?? null;

		return $call !== null && $call->getNode() === $node ? $call : null;
	}

	/**
	 * @return list<self>
	 */
	public function closures(): array
	{
		$closures = [];
		foreach ($this->closureNodes as [$closure]) {
			$closures[] = self::of($closure, $this->phpVersionId);
		}

		return $closures;
	}

	/**
	 * The closures and arrow functions created while computing a place the statements write (`$a[fn () => 1] = 2`).
	 *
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
				$closures[] = self::of($this->closureNodes[$index][0], $this->phpVersionId);
			}
		}

		return $closures;
	}

}
