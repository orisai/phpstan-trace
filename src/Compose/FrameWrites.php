<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Includes\IncludeReach;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Foreach_;
use function array_keys;
use function count;
use function in_array;
use function is_string;
use function spl_object_id;

/**
 * What the variables of a frame the trace does not run may hold, for the callables written there: by every write of
 * its body, of the closures sharing a variable with it by reference and of the function-likes the callable is nested in.
 *
 * @internal
 */
final class FrameWrites
{

	private const WRITES = [
		VariableEffect::WRITE => true,
		VariableEffect::BIND => true,
		VariableEffect::MAY_WRITE => true,
	];

	private Frame $frame;

	private PathState $state;

	private TraceHooks $hooks;

	/** @var callable(CallLike, int, VariableEffects): bool */
	private $byReference;

	/** @var callable(Stmt): IncludeReach */
	private $included;

	/** @var list<FunctionLike> */
	private array $around;

	/** @var list<VariableEffects> */
	private array $bodies = [];

	/** @var array<int, array{int, Closure|ArrowFunction}> by body: the body creating the closure, and the closure */
	private array $creations = [];

	/** The body holding the callable. */
	private int $innermost = 0;

	/** @var list<array{int, VariableEffect, list<string>, array{CallLike, int}|null}> */
	private array $writes = [];

	/** @var array<string, string> a variable to another one it is one variable with */
	private array $shared = [];

	/** @var array<string, array<string, true>> */
	private array $known;

	/** @var array<string, array<string, true>> */
	private array $held = [];

	/** @var array<int, array<string, array<string, true>>> by effect and name */
	private array $assigned = [];

	/**
	 * @param array<string, array<string, true>> $known what a domain knows some variables of the frame to hold
	 * @param list<FunctionLike> $around the function-likes of the body holding the callable, outermost first
	 * @param callable(CallLike, int, VariableEffects): bool $byReference whether the callee declares that it takes the
	 *     argument at the position by reference
	 * @param callable(Stmt): IncludeReach $included
	 */
	public function __construct(
		Frame $frame,
		array $around,
		PathState $state,
		array $known,
		TraceHooks $hooks,
		callable $byReference,
		callable $included
	)
	{
		$this->frame = $frame;
		$this->around = $around;
		$this->state = $state->withoutActivation($frame->activation());
		$this->known = $known;
		$this->hooks = $hooks;
		$this->byReference = $byReference;
		$this->included = $included;
		$this->read(VariableEffects::of($frame->getNode()));
		$this->solve(false);
		$this->solve(true);
	}

	/**
	 * What the callable takes of a variable: by value what the writes reaching its creation leave, by reference what any
	 * write leaves.
	 *
	 * @return array<string, true>
	 */
	public function takenBy(Expr $callable, string $name, bool $byReference): array
	{
		return $this->taken($this->innermost, $callable, $name, $byReference);
	}

	/**
	 * @return array<string, true>
	 */
	private function taken(int $body, Expr $callable, string $name, bool $byReference): array
	{
		$flow = $this->bodies[$body]->flow();
		$reaching = $byReference || $flow->isOpen() || !$flow->knows($callable)
			? null
			: $flow->reachingWrites($callable, $name);
		if ($reaching === null || $reaching->getPartial() !== []) {
			return $this->held[$this->variable($body, $name)] ?? [];
		}

		$ids = [];
		foreach ($reaching->getEffects() as $effect) {
			$ids += $this->assigned[spl_object_id($effect)][$name] ?? [];
		}

		return $ids;
	}

	private function read(VariableEffects $effects): int
	{
		$body = count($this->bodies);
		$this->bodies[] = $effects;
		if (in_array($effects->getNode(), $this->around, true)) {
			$this->innermost = $body;
		}

		$names = [];
		foreach ($effects->effects() as $effect) {
			if ($effect->getName() !== null && $effect->getName() !== 'this') {
				$names[$effect->getName()] = true;
			}
		}

		$every = array_keys($names);
		$arguments = $effects->argumentEffects();
		foreach ($effects->effects() as $index => $effect) {
			if ($effect->getTier() === Tier::NEVER || $effect->getName() === 'this' || !self::writes($effect)) {
				continue;
			}

			$name = $effect->getName();
			$this->writes[] = [$body, $effect, $name === null ? $every : [$name], $arguments[$index] ?? null];
			$referenced = self::referencedLocal($effect);
			if ($referenced !== null && $name !== null) {
				$this->share($this->variable($body, $name), $this->variable($body, $referenced));
			}
		}

		foreach ($effects->declarations() as $declaration) {
			$node = $declaration->getNode();
			$shares = [];
			foreach ($node instanceof Closure ? $node->uses : [] as $use) {
				if ($use->byRef && is_string($use->var->name)) {
					$shares[] = $use->var->name;
				}
			}

			if ($shares === [] && !in_array($node, $this->around, true)) {
				continue;
			}

			$inner = $this->read($declaration->effects());
			if ($node instanceof Closure || $node instanceof ArrowFunction) {
				$this->creations[$inner] = [$body, $node];
			}

			foreach ($shares as $name) {
				$this->share($this->variable($inner, $name), $this->variable($body, $name));
			}
		}

		return $body;
	}

	/**
	 * Runs the writes until no variable gains an object: a value may be read from another variable.
	 *
	 * @param bool $unknown whether a value of no known object is any object: once every known one reached its variables
	 */
	private function solve(bool $unknown): void
	{
		do {
			$grew = false;
			$probes = [];
			foreach ($this->writes as [$body, $effect, $names, $argument]) {
				foreach ($names as $name) {
					$variable = $this->variable($body, $name);
					$held = $this->held[$variable] ?? [];
					$probes[$body] ??= $this->probe($body);
					$ids = $this->value($body, $effect, $name, $argument, $probes[$body])
						+ ($body === 0 ? $this->known[$name] ?? [] : []);
					if (!$unknown) {
						unset($ids[ValueId::UNKNOWN]);
					}

					$this->assigned[spl_object_id($effect)][$name] = $ids;
					$joined = $held + $ids;
					if (count($joined) !== count($held)) {
						$this->held[$variable] = $joined;
						$grew = true;
					}
				}
			}
		} while ($grew);
	}

	/** The path with the variables of the body holding what is known of them so far. */
	private function probe(int $body): PathState
	{
		$probe = $this->state;
		foreach ($this->writes as [$written, , $names]) {
			foreach ($written === $body ? $names : [] as $name) {
				$probe = $probe->withLocal(
					$this->frame->activation(),
					$name,
					$this->held[$this->variable($body, $name)] ?? [],
				);
			}
		}

		return $probe;
	}

	/**
	 * What one write leaves in the variable, as a frame the trace runs would hold it.
	 *
	 * @param array{CallLike, int}|null $argument the call and the position of the argument the effect is of
	 * @return array<string, true>
	 */
	private function value(int $body, VariableEffect $effect, string $name, ?array $argument, PathState $probe): array
	{
		$unknown = [ValueId::UNKNOWN => true];
		$reason = $effect->getReason();
		$value = $effect->getValue();
		$node = $effect->getPoint()->getNode();
		if ($reason->is(Reason::REFERENCE)) {
			return $value === null || self::isLocal($value)
				? []
				: Values::of($value, $this->frame, $probe, $this->hooks, $name) + $unknown;
		}

		if ($value !== null) {
			return Values::stored($value, Values::of($value, $this->frame, $probe, $this->hooks, $name));
		}

		if ($reason->is(Reason::REFERENCED)) {
			return $node instanceof AssignRef && self::isLocal($node->var) ? [] : $unknown;
		}

		if ($reason->is(Reason::PARAMETER)) {
			return $this->parameter($this->bodies[$body]->getNode(), $name) ? $unknown : [];
		}

		if ($reason->is(Reason::CLOSURE_USE) || $reason->is(Reason::ARROW_FUNCTION)) {
			$creation = $this->creations[$body] ?? null;

			return $creation === null || $effect->getKind() === VariableEffect::BIND
				? []
				: $this->taken($creation[0], $creation[1], $name, false);
		}

		if ($reason->is(Reason::BY_REFERENCE)) {
			return $argument !== null && ($this->byReference)($argument[0], $argument[1], $this->bodies[$body])
				? $unknown
				: [];
		}

		if ($reason->is(Reason::INCLUDE) && $this->bodies[$body]->structure()->knows($node)) {
			$chain = $this->bodies[$body]->structure()->chainOf($node);
			$reach = $chain === [] ? null : ($this->included)($chain[count($chain) - 1]->getStatement());

			return $reach === null || ($reach->reaches($name) && $reach->writes($name)) ? $unknown : [];
		}

		if ($effect->getKind() === VariableEffect::WRITE && $node instanceof Foreach_) {
			return $this->iterated($node, $reason, $probe);
		}

		return $effect->getKind() === VariableEffect::WRITE && $node instanceof Assign
			? $this->destructured($node, $name, $probe)
			: $unknown;
	}

	/**
	 * What a foreach assigns, as Composer::iterating() reads it.
	 *
	 * @return array<string, true>
	 */
	private function iterated(Foreach_ $loop, Reason $reason, PathState $probe): array
	{
		if ($loop->expr instanceof Expr\Array_) {
			return $this->items($loop->expr, $probe);
		}

		$elements = [];
		if ($reason->is(Reason::FOREACH, 'value')) {
			$elements = $loop->expr instanceof PropertyFetch
				? Values::of($loop->expr, $this->frame, $probe, $this->hooks)
				: $this->hooks->iterated($loop->expr, $this->frame, $probe);
		}

		return $elements === [] ? [ValueId::UNKNOWN => true] : $elements;
	}

	/**
	 * The objects an array literal holds.
	 *
	 * @return array<string, true>
	 */
	private function items(Expr\Array_ $array, PathState $probe): array
	{
		$ids = [];
		foreach ($array->items as $item) {
			$ids += $item->value instanceof Expr\Array_
				? $this->items($item->value, $probe)
				: Values::stored(
					$item->value,
					Values::of($item->value, $this->frame, $probe, $this->hooks),
				);
		}

		return $ids;
	}

	/**
	 * What a destructuring assigns to the variable: the item of an array literal under its key, any object otherwise.
	 *
	 * @return array<string, true>
	 */
	private function destructured(Assign $assign, string $name, PathState $probe): array
	{
		$targets = ArrayLocals::targets($assign->var);
		$items = $targets === null ? null : ArrayLocals::literal($assign->expr);
		if ($targets === null || $items === null) {
			return [ValueId::UNKNOWN => true];
		}

		$ids = [];
		foreach ($targets as $key => $target) {
			$item = $items[$key] ?? null;
			if ($target === $name && $item !== null) {
				$ids += Values::stored($item, Values::of($item, $this->frame, $probe, $this->hooks));
			}
		}

		return $ids;
	}

	/** Whether the parameter may hold an object: as one of a body entered from outside. */
	private function parameter(FunctionLike $node, string $name): bool
	{
		foreach ($node->getParams() as $param) {
			if ($param->var instanceof Variable && $param->var->name === $name) {
				return $param->byRef || Composer::mayHoldObject($param);
			}
		}

		return true; // @codeCoverageIgnore the implicit parameter of a set hook, which is no body of a frame
	}

	/** Whether the effect may leave another value in its variable; one leaving no object (`++`, `unset()`) does not count. */
	private static function writes(VariableEffect $effect): bool
	{
		return isset(self::WRITES[$effect->getKind()])
			|| (
				$effect->getKind() === VariableEffect::EXPOSED
				&& ($effect->getReason()->is(Reason::GLOBAL) || $effect->getReason()->is(Reason::STATIC))
			);
	}

	/** The local a local is made a reference to (`$name = &$local`). */
	private static function referencedLocal(VariableEffect $effect): ?string
	{
		$value = $effect->getReason()->is(Reason::REFERENCE) ? $effect->getValue() : null;

		return $value instanceof Variable && self::isLocal($value) && is_string($value->name) ? $value->name : null;
	}

	private static function isLocal(Expr $expr): bool
	{
		return $expr instanceof Variable && is_string($expr->name) && $expr->name !== 'this';
	}

	private function share(string $one, string $other): void
	{
		if ($one !== $other) {
			$this->shared[$one] = $other;
		}
	}

	/** The variable standing for all it is one variable with. */
	private function variable(int $body, string $name): string
	{
		$variable = $body . "\0" . $name;
		while (isset($this->shared[$variable])) {
			$variable = $this->shared[$variable];
		}

		return $variable;
	}

}
