<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Cast\Object_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Expr\YieldFrom;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Return_;
use function array_key_first;
use function assert;
use function count;
use function in_array;
use function is_string;
use function ksort;
use function min;
use function spl_object_id;
use function strlen;
use function strpos;
use function substr;

/**
 * The identity facts of a body: a forward pass over its control flow to a fixpoint, whose state holds per path what each
 * variable, array element and field may hold, the escaped objects, reference groups and variables bound outside.
 *
 * @phpstan-type Set array<string, true>
 * @phpstan-type Value array{Set, array<string, Set>|null}
 * @phpstan-type State array{
 *     v: array<string, Set>,
 *     e: array<string, array<string, Set>>,
 *     f: array<string, array<string, Set>>,
 *     x: array<string, int>,
 *     g: array<string, array<string, int>>,
 *     b: array<string, true>,
 *     p: array<string, Set>,
 *     c: array<int, Set>,
 *     s: array<int, Value>,
 *     k: array<string, Set>
 * }
 *
 * @internal
 */
final class ObjectFlow
{

	public const NONE = '-';

	public const UNKNOWN = '?';

	private const MAX_ROUNDS = 256;

	private static int $visits = 0;

	private VariableEffects $facts;

	private ControlFlow $flow;

	/** @var list<VariableEffect> */
	private array $effects;

	private ?Assumptions $assumptions;

	private ?ScopeFacts $scope;

	/**
	 * @var array{
	 *     blocks: list<list<int>>,
	 *     successors: list<list<int>>,
	 *     throws: array<int, int>,
	 *     ends: array<int, int>,
	 *     endTargets: array<int, list<int>>,
	 *     throwsAtStart: array<int, true>,
	 *     stops: list<array{string, Node, int, int}>,
	 *     operations: list<Node>,
	 *     definite: array<int, true>,
	 *     open: bool
	 * }
	 */
	private array $graph;

	/** @var array<int, Call> */
	private array $calls = [];

	/** @var array<string, int> */
	private array $sites = [];

	/** @var array<string, array{string, Node|null, string|null, CallPayload|null}> */
	private array $meta = [];

	/** @var array<int, list<array{string, Node}>> */
	private array $stops = [];

	private bool $recording = false;

	/** @var array<int, State> */
	private array $before = [];

	/** @var array<string, array{string, string, Node, Reason, array<int, int>}> */
	private array $events = [];

	/** @var array<string, Set> */
	private array $sources = [];

	/** @var array<int, array{CallLike, string, string}> */
	private array $discarded = [];

	/** @var array<int, Set> */
	private array $made = [];

	/** @var array<string, array<int, int>> base id => the positions its site runs at */
	private array $created = [];

	private int $position = 0;

	/**
	 * @param list<VariableEffect> $effects
	 */
	private function __construct(
		VariableEffects $facts,
		ControlFlow $flow,
		array $effects,
		?Assumptions $assumptions,
		?ScopeFacts $scope
	)
	{
		$this->facts = $facts;
		$this->flow = $flow;
		$this->effects = $effects;
		$this->assumptions = $assumptions;
		$this->scope = $scope;
		$this->graph = $flow->graph();
	}

	/**
	 * @param list<VariableEffect> $effects the effects the flow orders (the scope tier's for its flow)
	 */
	public static function build(
		VariableEffects $facts,
		ControlFlow $flow,
		array $effects,
		?Assumptions $assumptions,
		?ScopeFacts $scope
	): ObjectFacts
	{
		return (new self($facts, $flow, $effects, $assumptions, $scope))->run();
	}

	public static function visits(): int
	{
		return self::$visits;
	}

	private function run(): ObjectFacts
	{
		foreach ($this->facts->calls() as $call) {
			$this->calls[spl_object_id($call->getNode())] = $call;
		}

		foreach ($this->graph['stops'] as [$kind, $node, , $position]) {
			foreach ($this->flow->aliasesOf($position) as $aliased) {
				$this->stops[$aliased][] = [$kind, $node];
			}
		}

		if ($this->graph['open']) {
			return new ObjectFacts($this->flow, [], [], [], [], true);
		}

		$in = [ControlFlow::ENTRY => self::initial()];
		$work = [ControlFlow::ENTRY => true];
		$rounds = [];
		while ($work !== []) {
			$block = array_key_first($work);
			unset($work[$block]);
			$rounds[$block] = ($rounds[$block] ?? 0) + 1;
			if ($rounds[$block] > self::MAX_ROUNDS) {
				return new ObjectFacts($this->flow, [], [], [], [], true);
			}

			assert(isset($in[$block]));
			foreach ($this->transfer($block, $in[$block]) as [$successor, $out]) {
				$known = $in[$successor] ?? null;
				$joined = $known === null ? $out : self::join($known, $out);
				// @phpstan-ignore notEqual.notAllowed (sets compare as sets, whatever their order)
				if ($known === null || $joined != $known) {
					$in[$successor] = $joined;
					$work[$successor] = true;
				}
			}
		}

		$this->recording = true;
		ksort($in);
		foreach ($in as $block => $state) {
			$this->transfer($block, $state);
		}

		$objects = [];
		foreach ($this->meta as $id => [$kind, $node, $name, $payload]) {
			$sources = [];
			foreach ($this->sources[$id] ?? [] as $source => $_) {
				$sources[] = $source;
			}

			$objects[$id] = new LocalObject($id, $kind, $node, false, $name, $payload, $sources);
			$objects[$id . '*'] = new LocalObject($id . '*', $kind, $node, true, $name, $payload, $sources);
		}

		$events = [];
		foreach ($this->events as [$kind, $id, $node, $reason, $positions]) {
			$tier = null;
			foreach ($positions as $at) {
				$tier = $tier === null ? $at : Tier::join($tier, $at);
			}

			$events[] = new ObjectEvent($kind, $objects[$id], $node, $tier ?? Tier::NEVER, $reason, $positions);
		}

		$discarded = [];
		foreach ($this->discarded as [$call, $copy, $how]) {
			$discarded[] = new ObjectEvent(
				ObjectEvent::DISCARDED_COPY,
				$objects[$copy],
				$call,
				Tier::NEVER,
				new Reason(ObjectEvent::DISCARDED_COPY, $how),
			);
		}

		return new ObjectFacts($this->flow, $this->before, $objects, $events, $discarded, false, $this->created);
	}

	/**
	 * @return State
	 */
	private static function initial(): array
	{
		return [
			'v' => [],
			'e' => [],
			'f' => [],
			'x' => [LocalObject::THIS => Tier::CERTAIN],
			'g' => [],
			'b' => [],
			'p' => [],
			'c' => [],
			's' => [],
			'k' => [],
		];
	}

	/**
	 * @param State $state
	 * @return list<array{int, State}>
	 */
	private function transfer(int $block, array $state): array
	{
		if ($this->recording && $block === ControlFlow::ENTRY) {
			$this->meta[LocalObject::THIS] = [LocalObject::THIS, null, null, null];
		}

		$steps = $this->graph['blocks'][$block];
		$end = $this->graph['ends'][$block] ?? null;
		$thrown = $state;
		$stopped = false;
		foreach ($steps as $offset => $index) {
			$this->at($block, $offset, $state);
			if ($end !== null && $offset > $end) {
				break;
			}

			$this->made = [];
			if (!$this->step($index, $state)) {
				$stopped = true;

				break;
			}

			if (!isset($this->graph['throwsAtStart'][$block])) {
				$thrown = self::join($thrown, $state);
			}
		}

		if (!$stopped && $end === null) {
			$this->at($block, count($steps), $state);
		}

		$out = [];
		$targets = $end !== null ? $this->graph['endTargets'][$block] ?? null : null;
		if (!$stopped || $targets !== null) {
			foreach ($end !== null ? $targets ?? [ControlFlow::EXIT] : $this->graph['successors'][$block] as $successor) {
				$out[] = [$successor, $state];
			}
		}

		if (isset($this->graph['throws'][$block])) {
			$out[] = [$this->graph['throws'][$block], $thrown];
		}

		return $out;
	}

	/**
	 * @param State $state
	 */
	private function at(int $block, int $offset, array &$state): void
	{
		$this->position = $block * ControlFlow::BLOCK + $offset;
		if ($this->recording) {
			$this->before[$this->position] = $state;
		}

		foreach ($this->stops[$this->position] ?? [] as [$kind, $node]) {
			$this->made = [];
			$value = null;
			if ($kind === StoppingPoint::RETURN) {
				$value = $node instanceof Return_ ? $node->expr : ($node instanceof Expr ? $node : null);
			} elseif ($kind === StoppingPoint::THROW && $node instanceof Throw_) {
				$value = $node->expr;
			}

			if ($value === null) {
				continue;
			}

			$ids = $this->flatten($state, $this->evaluate($value, $state));
			foreach ($ids as $id => $_) {
				if ($kind === StoppingPoint::RETURN) {
					$this->event(ObjectEvent::RETURN, $id, $node, Tier::NEVER, new Reason(ObjectEvent::RETURN));
				}
			}

			$this->escape($state, $ids, Tier::CERTAIN, $node);
		}
	}

	/**
	 * @param State $state
	 */
	private function step(int $index, array &$state): bool
	{
		if ($index <= ControlFlow::OPERATION) {
			return $this->operation($this->graph['operations'][ControlFlow::OPERATION - $index], $state);
		}

		$effect = $this->effects[$index];
		if ($effect->getTier() === Tier::NEVER) {
			return true;
		}

		$certain = $effect->getTier() === Tier::CERTAIN || isset($this->graph['definite'][$index]);
		$name = $effect->getName();
		$kind = $effect->getKind();
		$reason = $effect->getReason();
		$node = $effect->getPoint()->getNode();
		if ($name === null) {
			if (
				$kind === VariableEffect::MAY_WRITE
				|| (
					$kind === VariableEffect::WRITE
					&& $effect->getVariable() !== null
				)
			) {
				foreach ($state['v'] as $known => $_) {
					$this->assign(
						$state,
						$known,
						[[$this->fresh($state, LocalObject::OPAQUE, $node, '*') => true], null],
						false,
					);
				}
			} elseif ($kind === VariableEffect::STORE) {
				$this->store($state, $effect, $node, $certain);
			}

			return true;
		}

		switch ($kind) {
			case VariableEffect::READ:
			case VariableEffect::GUARDED_READ:
				$variable = $effect->getVariable();
				if ($variable !== null && $name !== 'this') {
					$state['s'][spl_object_id($variable)] = [
						$state['v'][$name] ?? [self::NONE => true],
						$state['e'][$name] ?? null,
					];
				}

				break;
			case VariableEffect::WRITE:
				$this->write($state, $effect, $name, $node, $certain);

				break;
			case VariableEffect::UPDATE:
				$this->assign($state, $name, [[self::NONE => true], null], true);

				break;
			case VariableEffect::UNSET:
				$this->unbind($state, $name);
				$state['v'][$name] = [self::NONE => true];
				unset($state['e'][$name]);

				break;
			case VariableEffect::BIND:
				$this->bind($state, $effect, $name, $node);

				break;
			case VariableEffect::EXPOSED:
				if ($reason->is(Reason::GLOBAL) || $reason->is(Reason::STATIC)) {
					$this->unbind($state, $name);
					$state['v'][$name] = [$this->fresh($state, LocalObject::OPAQUE, $node, $name) => true];
					unset($state['e'][$name]);
					$state['b'][$name] = true;
				}

				break;
			case VariableEffect::WRITE_THROUGH:
				$this->writeThrough($state, $effect, $name, $node, $certain);

				break;
			case VariableEffect::MAY_WRITE:
				$assumed = $this->assumptions !== null ? $this->assumptions->tierAt($node, $name) : null;
				if ($assumed === Tier::NEVER) {
					break;
				}

				$this->assign(
					$state,
					$name,
					[[$this->fresh($state, LocalObject::OPAQUE, $node, $name) => true], null],
					$assumed === Tier::CERTAIN,
				);
				unset($state['e'][$name]);

				break;
		}

		return true;
	}

	/**
	 * @param State $state
	 */
	private function write(array &$state, VariableEffect $effect, string $name, Node $node, bool $certain): void
	{
		$reason = $effect->getReason();
		if ($reason->is(Reason::PARAMETER)) {
			$value = strpos($reason->getDetail(), '...') !== false
				? [[self::NONE => true], null]
				: [[$this->external($state, LocalObject::PARAMETER, $name) => true], null];
		} elseif ($reason->is(Reason::CLOSURE_USE) || $reason->is(Reason::ARROW_FUNCTION)) {
			$value = [[$this->external($state, LocalObject::CAPTURED, $name) => true], null];
		} elseif ($reason->is(Reason::CATCH)) {
			$value = [[$this->fresh($state, LocalObject::CAUGHT, $node) => true], null];
		} elseif ($reason->is(Reason::FOREACH) && $node instanceof Foreach_) {
			$value = $this->iterated($state, $node, $reason->getDetail() === 'key');
		} elseif ($reason->is(Reason::LIST)) {
			$value = $this->listed($state, $effect, $node);
		} elseif ($effect->getValue() !== null) {
			$value = $this->evaluate($effect->getValue(), $state);
		} else {
			$value = [[$this->fresh($state, LocalObject::OPAQUE, $node, $name) => true], null];
		}

		$this->assign($state, $name, $value, $certain);
	}

	/**
	 * @param State $state
	 * @return Value
	 */
	private function iterated(array &$state, Foreach_ $foreach, bool $key): array
	{
		$subject = $this->evaluate($foreach->expr, $state);
		$objects = self::objectsOf($subject[0]);
		if ($objects !== []) {
			foreach ($objects as $id => $_) {
				$this->event(
					ObjectEvent::CALL,
					$id,
					$foreach,
					Tier::POSSIBLE,
					new Reason('iterated'),
				);
			}

			if (!$key) {
				$this->unknownCode($state, $foreach);
			}
		}

		if ($key) {
			return [$objects !== [] ? [$this->fresh(
				$state,
				LocalObject::ITERATED,
				$foreach,
				'key',
			) => true] : [self::NONE => true], null];
		}

		$ids = [];
		if ($subject[1] !== null && $objects === []) {
			foreach ($subject[1] as $items) {
				$ids += $items;
			}

			if ($ids === []) {
				return [[self::NONE => true], null];
			}

			return [$this->materialized($state, $ids, $foreach), null];
		}

		return [[$this->fresh($state, LocalObject::ITERATED, $foreach) => true], null];
	}

	/**
	 * @param State $state
	 * @return Value
	 */
	private function listed(array &$state, VariableEffect $effect, Node $node): array
	{
		$list = null;
		$items = null;
		if ($node instanceof Assign && $node->var instanceof List_) {
			$list = $node->var;
			$items = $this->evaluate($node->expr, $state)[1];
		} elseif ($node instanceof Foreach_) {
			// What a foreach destructures is an element of unknown structure.
			$this->iterated($state, $node, false);
		}

		$variable = $effect->getVariable();
		if ($list !== null && $items !== null) {
			$position = 0;
			foreach ($list->items as $item) {
				if ($item === null) {
					$position++;

					continue;
				}

				$key = $item->key === null ? (string) $position++ : self::literalKey($item->key);
				if ($item->value === $variable) {
					if ($key === null) {
						break;
					}

					$ids = ($items[$key] ?? []) + ($items[self::UNKNOWN] ?? []);
					if (!isset($items[$key]) && !isset($items[self::UNKNOWN])) {
						$ids[self::NONE] = true;
					}

					return [$this->materialized($state, $ids, $node), null];
				}
			}
		}

		return [[$this->fresh($state, LocalObject::OPAQUE, $node, $effect->getName() ?? '') => true], null];
	}

	/**
	 * @param State $state
	 */
	private function bind(array &$state, VariableEffect $effect, string $name, Node $node): void
	{
		$reason = $effect->getReason();
		if ($reason->is(Reason::PARAMETER)) {
			$state['v'][$name] = [$this->external($state, LocalObject::PARAMETER, $name) => true];
			$state['b'][$name] = true;

			return;
		}

		if ($reason->is(Reason::CLOSURE_USE)) {
			$state['v'][$name] = [$this->external($state, LocalObject::CAPTURED, $name) => true];
			$state['b'][$name] = true;

			return;
		}

		if ($reason->is(Reason::REFERENCED)) {
			$state['v'][$name] ??= [self::NONE => true];

			return;
		}

		if ($reason->is(Reason::FOREACH) && $node instanceof Foreach_) {
			[$iterated] = $this->iterated($state, $node, false);
			$this->unbind($state, $name);
			$state['v'][$name] = $iterated;
			unset($state['e'][$name]);
			$state['b'][$name] = true;
			if ($node->expr instanceof Variable && is_string($node->expr->name)) {
				unset($state['e'][$node->expr->name]);
			}

			return;
		}

		$source = $effect->getValue();
		$this->unbind($state, $name);
		if ($source instanceof Variable && is_string($source->name)) {
			$other = $source->name;
			$group = $state['g'][$other] ?? [];
			$group[$other] = Tier::CERTAIN;
			unset($group[$name]);
			$state['g'][$name] = $group;
			foreach ($group as $member => $tier) {
				$state['g'][$member][$name] = $tier;
			}

			$state['v'][$name] = $state['v'][$other] ?? [self::NONE => true];
			if (isset($state['e'][$other])) {
				$state['e'][$name] = $state['e'][$other];
			} else {
				unset($state['e'][$name]);
			}

			if (isset($state['b'][$other])) {
				$state['b'][$name] = true;
			}

			if (isset($state['p'][$other])) {
				$state['p'][$name] = $state['p'][$other];
			}

			return;
		}

		$held = $source !== null ? $this->evaluate($source, $state)[0] : [];
		$state['v'][$name] = $this->materialized($state, $held + [self::UNKNOWN => true], $node);
		unset($state['e'][$name]);
		if (
			($source instanceof PropertyFetch || $source instanceof NullsafePropertyFetch)
			&& $source->name instanceof Identifier
		) {
			foreach (self::objectsOf($this->evaluate($source->var, $state)[0]) as $holder => $_) {
				$state['p'][$name][$holder . "\0" . $source->name->toString()] = true;
			}
		} else {
			$state['b'][$name] = true;
		}
	}

	/**
	 * @param State $state
	 */
	private function unbind(array &$state, string $name): void
	{
		foreach ($state['g'][$name] ?? [] as $member => $_) {
			unset($state['g'][$member][$name]);
			if ($state['g'][$member] === []) {
				unset($state['g'][$member]);
			}
		}

		unset($state['g'][$name], $state['b'][$name], $state['p'][$name]);
	}

	/**
	 * @param State $state
	 * @param Value $value
	 */
	private function assign(array &$state, string $name, array $value, bool $strong): void
	{
		$targets = [$name => $strong ? Tier::CERTAIN : Tier::POSSIBLE];
		foreach ($state['g'][$name] ?? [] as $member => $tier) {
			$targets[$member] = $strong && $tier === Tier::CERTAIN ? Tier::CERTAIN : Tier::POSSIBLE;
		}

		foreach ($targets as $target => $tier) {
			if ($tier === Tier::CERTAIN || !isset($state['v'][$target])) {
				$state['v'][$target] = $value[0] + ($tier === Tier::CERTAIN ? [] : [self::NONE => true]);
				if ($value[1] !== null && $tier === Tier::CERTAIN) {
					$state['e'][$target] = $value[1];
				} else {
					unset($state['e'][$target]);
				}
			} else {
				$state['v'][$target] += $value[0];
				if ($value[1] !== null && isset($state['e'][$target])) {
					$state['e'][$target] = self::joinItems($state['e'][$target], $value[1]);
				} else {
					unset($state['e'][$target]);
				}
			}

			foreach ($state['p'][$target] ?? [] as $field => $_) {
				$separator = (int) strpos($field, "\0");
				$holder = substr($field, 0, $separator);
				$key = substr($field, $separator + 1);
				$state['f'][$holder][$key] = ($state['f'][$holder][$key] ?? [self::UNKNOWN => true]) + $value[0];
			}
		}

		if (isset($state['p'][$name]) || isset($state['b'][$name])) {
			$this->escape($state, $this->flatten($state, $value), Tier::POSSIBLE, null);
		}
	}

	/**
	 * @param State $state
	 */
	private function writeThrough(array &$state, VariableEffect $effect, string $name, Node $node, bool $certain): void
	{
		$place = $effect->getPlace();
		if ($place === null || $place->getSteps() === []) {
			return;
		}

		$steps = $place->getSteps();
		$first = $steps[0];
		$removal = $effect->getReason()->is(Reason::UNSET);
		$value = $removal ? [[self::NONE => true], null] : $this->assigned($state, $node, $place->getExpr(), $name);
		$holders = $name === 'this' ? [LocalObject::THIS => true] : $state['v'][$name] ?? [];
		$objects = self::objectsOf($holders);
		$single = count($objects) === 1 && count($holders) === 1 && $certain;
		$property = $first->getKind() === PlaceStep::PROPERTY || $first->getKind() === PlaceStep::NULLSAFE_PROPERTY;
		$reason = new Reason($property ? 'property' : 'offset', $removal ? 'unset' : '');
		foreach ($objects as $id => $_) {
			// An offset of an object is its offsetSet() or offsetUnset(): a method the body cannot see.
			$this->event(
				ObjectEvent::WRITE,
				$id,
				$node,
				$single && $property ? Tier::CERTAIN : Tier::POSSIBLE,
				$reason,
			);
		}

		if ($property) {
			$key = $first->isDynamic() || $first->getKey() === null ? null : (string) $first->getKey();
			foreach ($objects as $id => $_) {
				$this->storeField(
					$state,
					$id,
					$key,
					$value,
					count($steps) > 1,
					$single && !self::isSummary($id),
					$node,
				);
			}

			return;
		}

		if ($objects !== []) {
			$this->escape($state, $objects + $this->flatten($state, $value), Tier::CERTAIN, $node);
			$this->unknownCode($state, $node);
		}

		if ($objects !== [] && !isset($holders[self::NONE]) && isset($state['v'][$name])) {
			return;
		}

		if (!isset($state['v'][$name])) {
			$state['v'][$name] = [self::NONE => true];
			$state['e'][$name] = [];
		}

		if (!isset($state['e'][$name])) {
			$this->escape($state, $this->flatten($state, $value), Tier::POSSIBLE, $node);

			return;
		}

		$key = $first->getKind() === PlaceStep::OFFSET && !$first->isDynamic() && $first->getKey() !== null
			? (string) $first->getKey()
			: null;
		if (count($steps) > 1) {
			$this->escape($state, $this->flatten($state, $value), Tier::POSSIBLE, $node);
			$state['e'][$name][$key ?? self::UNKNOWN][self::UNKNOWN] = true;

			return;
		}

		$ids = $this->flatten($state, $value);
		if ($key === null) {
			$state['e'][$name][self::UNKNOWN] = ($state['e'][$name][self::UNKNOWN] ?? []) + $ids;
		} elseif ($removal) {
			unset($state['e'][$name][$key]);
		} else {
			$state['e'][$name][$key] = $ids;
		}
	}

	/**
	 * @param State $state
	 * @param Value $value
	 * @param bool $deep a place inside the field is written
	 */
	private function storeField(
		array &$state,
		string $id,
		?string $key,
		array $value,
		bool $deep,
		bool $strong,
		Node $node
	): void
	{
		$ids = $this->flatten($state, $value);
		if ($deep || $key === null) {
			$this->escape($state, $ids, Tier::POSSIBLE, $node);
			if ($key === null) {
				foreach ($state['f'][$id] ?? [] as $known => $_) {
					$state['f'][$id][$known][self::UNKNOWN] = true;
				}
			} else {
				$state['f'][$id][$key] = ($state['f'][$id][$key] ?? []) + [self::UNKNOWN => true];
			}

			return;
		}

		if ($strong || !isset($state['f'][$id][$key])) {
			$state['f'][$id][$key] = $ids + ($strong ? [] : [self::UNKNOWN => true]);
		} else {
			$state['f'][$id][$key] += $ids;
		}

		if (isset($state['x'][$id])) {
			$this->escape($state, $ids, $state['x'][$id], $node);
		}
	}

	/**
	 * @param State $state
	 */
	private function store(array &$state, VariableEffect $effect, Node $node, bool $certain): void
	{
		$place = $effect->getPlace();
		if ($place === null) {
			return;
		}

		$value = $effect->getReason()->is(Reason::UNSET)
			? [[self::NONE => true], null]
			: $this->assigned($state, $node, $place->getExpr(), '');
		$base = $place->getBase();
		$steps = $place->getSteps();
		$objects = [];
		if ($base instanceof Expr && ($steps[0] ?? null) !== null
			&& $steps[0]->getKind() !== PlaceStep::STATIC_PROPERTY) {
			$held = $this->evaluate($base, $state)[0];
			$objects = self::objectsOf($held);
			$single = count($objects) === 1 && count($held) === 1 && $certain;
			foreach ($objects as $id => $_) {
				$this->event(
					ObjectEvent::WRITE,
					$id,
					$node,
					$single ? Tier::CERTAIN : Tier::POSSIBLE,
					new Reason('store'),
				);
				$first = $steps[0];
				if ($first->getKind() === PlaceStep::PROPERTY || $first->getKind() === PlaceStep::NULLSAFE_PROPERTY) {
					$key = $first->isDynamic() || $first->getKey() === null ? null : (string) $first->getKey();
					$this->storeField(
						$state,
						$id,
						$key,
						$value,
						count($steps) > 1,
						$single && !self::isSummary($id),
						$node,
					);
				}
			}
		}

		if ($objects === []) {
			$this->escape($state, $this->flatten($state, $value), Tier::CERTAIN, $node);
		}
	}

	/**
	 * The value an assignment's place receives: its right side when the effect is the assignment's own target.
	 *
	 * @param State $state
	 * @return Value
	 */
	private function assigned(array &$state, Node $node, Expr $target, string $name): array
	{
		if ($node instanceof Assign && $node->var === $target) {
			return $this->evaluate($node->expr, $state);
		}

		if ($node instanceof AssignOp || $node instanceof Expr\PreInc || $node instanceof Expr\PostInc
			|| $node instanceof Expr\PreDec || $node instanceof Expr\PostDec) {
			return $node instanceof AssignOp\Coalesce
				? $this->evaluate($node->expr, $state)
				: [[self::NONE => true], null];
		}

		return [[$this->fresh($state, LocalObject::OPAQUE, $node, $name) => true], null];
	}

	/**
	 * @param State $state
	 */
	private function operation(Node $node, array &$state): bool
	{
		if ($node instanceof Include_ || $node instanceof Eval_) {
			$this->unknownCode($state, $node);

			return true;
		}

		$call = $this->calls[spl_object_id($node)] ?? null;
		if ($call === null || !$node instanceof CallLike) {
			return true;
		}

		$id = spl_object_id($node);
		if ($node->isPartialFunctionApplication()) {
			$state['c'][$id] = [$this->callable($state, $node, $call) => true];

			return true;
		}

		if ($node instanceof FuncCall && $node->name instanceof Name && $node->name->toLowerString() === 'clone') {
			$state['c'][$id] = $this->cloneWith($state, $node);

			return true;
		}

		$effect = $this->effectOf($node);
		$receiver = [];
		if ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
			$receiver = $this->evaluate($node->var, $state)[0];
		} elseif (
			$node instanceof StaticCall
			&& $node->class instanceof Name
			&& in_array($node->class->toLowerString(), ['self', 'static', 'parent'], true)
		) {
			$receiver = [LocalObject::THIS => true];
		}

		if ($node instanceof FuncCall && $node->name instanceof Expr) {
			// A call of a value: a closure runs, an object's __invoke() is a method call on it.
			foreach (self::objectsOf($this->evaluate($node->name, $state)[0]) as $callee => $_) {
				if (($this->meta[self::base($callee)][0] ?? null) === LocalObject::CLOSURE) {
					$this->runClosure($state, $callee, $node);
				} else {
					$receiver[$callee] = true;
				}
			}
		}

		$objects = self::objectsOf($receiver);
		$single = count($objects) === 1 && count($receiver) === 1;
		$modifies = $effect->getReceiver();
		$reason = new Reason('callEffect', $effect->getReason());
		foreach ($objects as $object => $_) {
			$tier = $modifies === Tier::NEVER
				? Tier::NEVER
				: ($modifies === Tier::CERTAIN && $single ? Tier::CERTAIN : Tier::POSSIBLE);
			$this->event(ObjectEvent::CALL, $object, $node, $tier, $reason);
			if ($tier !== Tier::NEVER) {
				$this->touch($state, $object);
			}
		}

		$arguments = [];
		foreach ($call->getArguments() as $position => $arg) {
			$value = $this->evaluate($arg->value, $state);
			$arguments[$position] = $value;
			$this->handed($state, $node, $effect, $position, $arg, $value, $reason);
		}

		if ($effect->runsUnknownCode()) {
			// The callee holds its receiver as `$this`: it may keep it.
			$this->escape($state, $objects, Tier::CERTAIN, $node);
			$this->unknownCode($state, $node);
		}

		$result = $this->result($state, $node, $effect, $receiver, $arguments);
		if ($node instanceof NullsafeMethodCall) {
			$result[self::NONE] = true;
		}

		$state['c'][$id] = $result;

		return !$effect->terminates();
	}

	/**
	 * @param State $state
	 * @param Value $value
	 */
	private function handed(
		array &$state,
		CallLike $node,
		CallEffect $effect,
		int $position,
		Arg $arg,
		array $value,
		Reason $reason
	): void
	{
		$ids = $this->flatten($state, $value);
		$objects = self::objectsOf($ids);
		$single = count($objects) === 1 && count($ids) === 1 && !$arg->unpack;
		$modifies = $effect->getArgument($position);
		$runs = $effect->getCallable($position);
		foreach ($objects as $object => $_) {
			if (($this->meta[self::base($object)][0] ?? null) === LocalObject::CLOSURE) {
				if ($runs === CallEffect::RUNS_NOW) {
					$this->runClosure($state, $object, $node);
				}

				if (
					$runs === CallEffect::RUNS_LATER
					|| (
						$runs === CallEffect::RUNS_NOW
						&& $effect->runsUnknownCode()
					)
				) {
					$this->escape($state, [$object => true], Tier::CERTAIN, $node);
				}

				continue;
			}

			$tier = $modifies === Tier::NEVER
				? Tier::NEVER
				: ($modifies === Tier::CERTAIN && $single ? Tier::CERTAIN : Tier::POSSIBLE);
			$this->event(ObjectEvent::ARGUMENT, $object, $node, $tier, $reason);
			if ($tier !== Tier::NEVER) {
				$this->touch($state, $object);
			}

			if ($tier !== Tier::NEVER || $effect->runsUnknownCode()) {
				$this->escape($state, [$object => true], Tier::CERTAIN, $node);
			}
		}
	}

	/**
	 * @param State $state
	 * @param Set $receiver
	 * @param array<int, Value> $arguments
	 * @return Set
	 */
	private function result(array &$state, CallLike $node, CallEffect $effect, array $receiver, array $arguments): array
	{
		if ($node instanceof New_) {
			return [$this->fresh($state, LocalObject::NEW, $node) => true];
		}

		switch ($effect->getReturns()) {
			case CallEffect::RETURNS_RECEIVER:
				return $receiver !== [] ? $receiver : [$this->fresh($state, LocalObject::RESULT, $node) => true];
			case CallEffect::RETURNS_ARGUMENT:
				$returned = $arguments[(int) $effect->getReturnedArgument()] ?? null;

				return $returned !== null
					? $this->flatten($state, $returned)
					: [$this->fresh($state, LocalObject::RESULT, $node) => true];
			case CallEffect::RETURNS_FRESH:
				return [$this->fresh($state, LocalObject::FRESH_RESULT, $node) => true];
			case CallEffect::RETURNS_COPY:
			case CallEffect::RETURNS_COPY_OR_RECEIVER:
				$copy = $this->copy($state, $node, LocalObject::COPY, self::objectsOf($receiver), null);
				if ($effect->getReceiver() === Tier::NEVER) {
					$this->discard($node, $copy, $effect->getReturns());
				}

				return $effect->getReturns() === CallEffect::RETURNS_COPY
					? [$copy => true]
					: [$copy => true] + $receiver;
			case CallEffect::RETURNS_CHILD:
				$child = $this->fresh($state, LocalObject::CHILD, $node, '', $effect->getChild());
				foreach (self::objectsOf($receiver) as $holder => $_) {
					$key = 'child:' . $child;
					$state['f'][$holder][$key] = ($state['f'][$holder][$key] ?? []) + [$child => true];
					if (isset($state['x'][$holder])) {
						$this->escape($state, [$child => true], $state['x'][$holder], $node);
					}
				}

				return [$child => true];
			case CallEffect::RETURNS_NO_OBJECT:
				return [self::NONE => true];
		}

		return [$this->fresh($state, LocalObject::RESULT, $node) => true];
	}

	private function discard(CallLike $node, string $copy, string $how): void
	{
		if (!$this->recording) {
			return;
		}

		$structure = $this->facts->structure();
		if (!$structure->knows($node)) {
			return;
		}

		$chain = $structure->chainOf($node);
		$statement = $chain[count($chain) - 1]->getStatement();
		if ($statement instanceof Expression && $statement->expr === $node) {
			$this->discarded[spl_object_id($node)] = [$node, self::base($copy), $how];
		}
	}

	private function effectOf(CallLike $node): CallEffect
	{
		$effect = $this->assumptions !== null ? $this->assumptions->callEffectAt($node) : null;
		if ($effect === null && $this->scope !== null) {
			$known = $this->scope->callAt($node);
			$effect = $known !== null ? $known->getEffect() : null;
		}

		return $effect ?? CallEffect::unknown();
	}

	/**
	 * A closure run by a call: what it captured may change, the variables it captured by reference may be rebound.
	 *
	 * @param State $state
	 */
	private function runClosure(array &$state, string $closure, Node $node): void
	{
		$this->event(ObjectEvent::RUN, $closure, $node, Tier::POSSIBLE, new Reason(ObjectEvent::RUN));
		foreach ($state['f'][$closure] ?? [] as $captured) {
			foreach (self::objectsOf($captured) as $object => $_) {
				$this->event(
					ObjectEvent::RUN,
					$object,
					$node,
					Tier::POSSIBLE,
					new Reason(ObjectEvent::RUN, 'captured'),
				);
				$this->touch($state, $object);
			}
		}

		foreach ($state['k'][$closure] ?? [] as $name => $_) {
			$this->assign(
				$state,
				$name,
				[[$this->fresh($state, LocalObject::OPAQUE, $node, $name) => true], null],
				false,
			);
		}
	}

	/**
	 * Code the body cannot see runs: every escaped object may be modified and its fields rebound, every variable bound
	 * outside may be rebound.
	 *
	 * @param State $state
	 */
	private function unknownCode(array &$state, Node $node): void
	{
		foreach ($state['x'] as $object => $_) {
			$this->event(
				ObjectEvent::UNKNOWN_CODE,
				$object,
				$node,
				Tier::POSSIBLE,
				new Reason(ObjectEvent::UNKNOWN_CODE),
			);
			$this->touch($state, $object);
		}

		foreach ($state['b'] as $name => $_) {
			$state['v'][$name] = ($state['v'][$name] ?? [self::NONE => true])
				+ [$this->fresh($state, LocalObject::OPAQUE, $node, $name) => true];
			unset($state['e'][$name]);
		}
	}

	/**
	 * @param State $state
	 */
	private function touch(array &$state, string $object): void
	{
		foreach ($state['f'][$object] ?? [] as $key => $_) {
			$state['f'][$object][$key][self::UNKNOWN] = true;
		}
	}

	/**
	 * @param State $state
	 * @param Set $ids
	 */
	private function escape(array &$state, array $ids, int $tier, ?Node $node): void
	{
		$work = $ids;
		while ($work !== []) {
			$id = array_key_first($work);
			unset($work[$id]);
			if ($id === self::NONE || $id === self::UNKNOWN || ($state['x'][$id] ?? Tier::NEVER) >= $tier) {
				continue;
			}

			$state['x'][$id] = $tier;
			if ($node !== null) {
				$this->event(ObjectEvent::ESCAPE, $id, $node, Tier::NEVER, new Reason(ObjectEvent::ESCAPE));
			}

			foreach ($state['f'][$id] ?? [] as $held) {
				$work += $held;
			}

			foreach ($state['k'][$id] ?? [] as $name => $_) {
				$state['b'][$name] = true;
			}
		}
	}

	/**
	 * @param State $state
	 * @return Value
	 */
	private function evaluate(Expr $expr, array &$state): array
	{
		self::$visits++;
		if ($expr instanceof Variable) {
			if (!is_string($expr->name)) {
				return [[$this->fresh($state, LocalObject::OPAQUE, $expr) => true], null];
			}

			if ($expr->name === 'this') {
				return [[LocalObject::THIS => true], null];
			}

			return $state['s'][spl_object_id($expr)]
				?? [$state['v'][$expr->name] ?? [self::NONE => true], $state['e'][$expr->name] ?? null];
		}

		if ($expr instanceof Assign || $expr instanceof AssignRef) {
			return $this->evaluate($expr->expr, $state);
		}

		if ($expr instanceof AssignOp\Coalesce || $expr instanceof Coalesce) {
			$left = $expr instanceof Coalesce
				? $this->evaluate($expr->left, $state)
				: $this->evaluate($expr->var, $state);
			$right = $expr instanceof Coalesce
				? $this->evaluate($expr->right, $state)
				: $this->evaluate($expr->expr, $state);

			return [$left[0] + $right[0], $left[1] !== null && $right[1] !== null ? self::joinItems(
				$left[1],
				$right[1],
			) : null];
		}

		if ($expr instanceof CallLike) {
			return [$state['c'][spl_object_id($expr)] ?? [$this->fresh(
				$state,
				LocalObject::RESULT,
				$expr,
			) => true], null];
		}

		$id = spl_object_id($expr);
		if (isset($this->made[$id])) {
			return [$this->made[$id], null];
		}

		if ($expr instanceof Clone_) {
			$sources = self::objectsOf($this->evaluate($expr->expr, $state)[0]);
			$effect = $this->assumptions !== null ? $this->assumptions->callEffectAt($expr) : null;
			if ($effect === null && $this->scope !== null) {
				$effect = $this->scope->cloneAt($expr);
			}

			return [$this->made[$id] = [$this->copy(
				$state,
				$expr,
				LocalObject::CLONE,
				$sources,
				$effect,
			) => true], null];
		}

		if ($expr instanceof Closure || $expr instanceof ArrowFunction) {
			return [$this->made[$id] = [$this->closure($state, $expr) => true], null];
		}

		if ($expr instanceof PropertyFetch || $expr instanceof NullsafePropertyFetch) {
			$base = $this->evaluate($expr->var, $state)[0];
			$ids = isset($base[self::NONE]) ? [self::NONE => true] : [];
			if (isset($base[self::UNKNOWN])) {
				$ids += [$this->fresh($state, LocalObject::OPAQUE, $expr) => true];
			}

			foreach (self::objectsOf($base) as $holder => $_) {
				$ids += $this->field(
					$state,
					$holder,
					$expr->name instanceof Identifier ? $expr->name->toString() : null,
					$expr,
				);
			}

			return [$ids, null];
		}

		if ($expr instanceof ArrayDimFetch) {
			return [$this->element($state, $expr), null];
		}

		if ($expr instanceof Array_) {
			return $this->array($state, $expr);
		}

		if ($expr instanceof Ternary) {
			$if = $this->evaluate($expr->if ?? $expr->cond, $state);
			$else = $this->evaluate($expr->else, $state);

			return [$if[0] + $else[0], $if[1] !== null && $else[1] !== null ? self::joinItems($if[1], $else[1]) : null];
		}

		if ($expr instanceof Match_) {
			$ids = [];
			foreach ($expr->arms as $arm) {
				$ids += $this->flatten($state, $this->evaluate($arm->body, $state));
			}

			return [$ids, null];
		}

		if ($expr instanceof Object_) {
			$this->flatten($state, $this->evaluate($expr->expr, $state), true);

			return [$this->made[$id] = [$this->fresh($state, LocalObject::FRESH_RESULT, $expr) => true], null];
		}

		if ($expr instanceof Yield_ || $expr instanceof YieldFrom) {
			$yielded = $expr instanceof Yield_ ? $expr->value : $expr->expr;
			if ($yielded !== null) {
				$this->escape($state, $this->flatten($state, $this->evaluate($yielded, $state)), Tier::CERTAIN, $expr);
			}

			return [$this->made[$id] = [$this->fresh($state, LocalObject::OPAQUE, $expr) => true], null];
		}

		if (
			$expr instanceof Include_
			|| $expr instanceof Eval_
			|| $expr instanceof ShellExec
			|| $expr instanceof ClassConstFetch
			|| $expr instanceof StaticPropertyFetch
		) {
			return [$this->made[$id] = [$this->fresh($state, LocalObject::OPAQUE, $expr) => true], null];
		}

		return [[self::NONE => true], null];
	}

	/**
	 * @param State $state
	 * @return Set
	 */
	private function field(array &$state, string $holder, ?string $key, Expr $read): array
	{
		if ($key === null) {
			$ids = [$this->fresh($state, LocalObject::OPAQUE, $read) => true];
			foreach ($state['f'][$holder] ?? [] as $held) {
				$ids += $held;
			}

			unset($ids[self::UNKNOWN]);

			return $ids;
		}

		$held = $state['f'][$holder][$key] ?? [self::UNKNOWN => true];
		if (!isset($held[self::UNKNOWN])) {
			return $held;
		}

		// What the field held is unknown: an object from outside, the same on the next read.
		unset($held[self::UNKNOWN]);
		$held[$this->fresh($state, LocalObject::OPAQUE, $read, $key)] = true;
		$state['f'][$holder][$key] = $held;

		return $held;
	}

	/**
	 * @param State $state
	 * @return Set
	 */
	private function element(array &$state, ArrayDimFetch $expr): array
	{
		$base = $this->evaluate($expr->var, $state);
		$key = $expr->dim !== null ? self::literalKey($expr->dim) : null;
		if ($expr->dim !== null && $key === null) {
			$this->evaluate($expr->dim, $state);
		}

		$ids = [];
		if (self::objectsOf($base[0]) !== [] || isset($base[0][self::UNKNOWN])) {
			$ids[$this->fresh($state, LocalObject::OPAQUE, $expr)] = true;
		}

		if (!isset($base[0][self::NONE])) {
			return $ids;
		}

		if ($base[1] === null || $expr->dim === null) {
			return $ids + [$this->fresh($state, LocalObject::OPAQUE, $expr, 'element') => true];
		}

		if ($key !== null) {
			$found = ($base[1][$key] ?? []) + ($base[1][self::UNKNOWN] ?? []);
			if (!isset($base[1][$key])) {
				$found[self::NONE] = true;
			}
		} else {
			$found = [self::NONE => true];
			foreach ($base[1] as $items) {
				$found += $items;
			}
		}

		return $ids + $this->materialized($state, $found, $expr);
	}

	/**
	 * @param State $state
	 * @return Value
	 */
	private function array(array &$state, Array_ $expr): array
	{
		$items = [];
		$position = 0;
		foreach ($expr->items as $item) {
			$value = $this->evaluate($item->value, $state);
			if ($item->unpack) {
				$items[self::UNKNOWN] = ($items[self::UNKNOWN] ?? []) + $this->flatten($state, $value);
				if ($value[1] === null) {
					$items[self::UNKNOWN][self::UNKNOWN] = true;
				}

				continue;
			}

			if ($item->key instanceof Int_) {
				$position = $item->key->value;
			}

			$key = $item->key === null || $item->key instanceof Int_
				? (string) $position++
				: self::literalKey($item->key);
			if ($item->key !== null && $key === null) {
				$this->evaluate($item->key, $state);
			}

			$ids = $this->flatten($state, $value, true);
			if ($key === null) {
				$items[self::UNKNOWN] = ($items[self::UNKNOWN] ?? []) + $ids;
			} else {
				$items[$key] = $ids;
			}
		}

		return [[self::NONE => true], $items];
	}

	/**
	 * @param State $state
	 * @param Set $sources
	 */
	private function copy(array &$state, Node $node, string $kind, array $sources, ?CallEffect $effect): string
	{
		$fields = null;
		$from = [];
		foreach ($sources as $source => $_) {
			$from[$source] = true;
			$this->event(ObjectEvent::CLONED, $source, $node, Tier::NEVER, new Reason($kind));
			$own = $state['f'][$source] ?? [];
			$fields = $fields === null ? $own : self::joinFields($fields, $own);
		}

		$copy = $this->fresh($state, $kind, $node);
		if ($this->recording) {
			$this->sources[$copy] = ($this->sources[$copy] ?? []) + $from;
		}

		$fields ??= [];
		$deep = $effect !== null ? $effect->getDeepClonedFields() : null;
		foreach ($fields as $key => $held) {
			if ($kind === LocalObject::COPY || $deep === null) {
				$held[self::UNKNOWN] = true;
			}

			$fields[$key] = $held;
		}

		foreach ($deep ?? [] as $key) {
			$fields[$key] = [$this->fresh($state, LocalObject::FRESH_RESULT, $node, $key) => true];
		}

		$state['f'][$copy] = $fields;
		if ($kind === LocalObject::CLONE && ($effect === null || $effect->runsUnknownCode())) {
			$this->unknownCode($state, $node);
		}

		return $copy;
	}

	/**
	 * PHP 8.5's clone($o, ['p' => $v]): a copy whose named properties hold the values; the original keeps its own.
	 *
	 * @param State $state
	 * @return Set
	 */
	private function cloneWith(array &$state, FuncCall $node): array
	{
		$args = $node->getArgs();
		if (!isset($args[0])) {
			return [self::NONE => true];
		}

		$sources = self::objectsOf($this->evaluate($args[0]->value, $state)[0]);
		$effect = $this->assumptions !== null ? $this->assumptions->callEffectAt($node) : null;
		if ($effect === null && $this->scope !== null) {
			$effect = $this->scope->cloneAt($node);
		}

		$copy = $this->copy($state, $node, LocalObject::CLONE, $sources, $effect);
		$with = isset($args[1]) ? $args[1]->value : null;
		if ($with === null) {
			return [$copy => true];
		}

		if (!$with instanceof Array_) {
			$this->flatten($state, $this->evaluate($with, $state), true);
			$this->touch($state, $copy);

			return [$copy => true];
		}

		foreach ($with->items as $item) {
			$value = $this->evaluate($item->value, $state);
			$key = $item->key !== null && !$item->unpack ? self::literalKey($item->key) : null;
			if ($key === null) {
				$this->escape($state, $this->flatten($state, $value), Tier::POSSIBLE, $node);
				$this->touch($state, $copy);

				continue;
			}

			$state['f'][$copy][$key] = $this->flatten($state, $value);
		}

		return [$copy => true];
	}

	/**
	 * @param State $state
	 * @param Closure|ArrowFunction $expr
	 */
	private function closure(array &$state, Expr $expr): string
	{
		$closure = $this->fresh($state, LocalObject::CLOSURE, $expr);
		$fields = [];
		if (!$expr->static) {
			$fields['this'] = [LocalObject::THIS => true];
		}

		if ($expr instanceof Closure) {
			foreach ($expr->uses as $use) {
				assert(is_string($use->var->name));
				if ($use->byRef) {
					$state['k'][$closure][$use->var->name] = true;
				} else {
					$fields['use:' . $use->var->name] = $this->flatten(
						$state,
						[$state['v'][$use->var->name] ?? [self::NONE => true], $state['e'][$use->var->name] ?? null],
					);
				}
			}
		} else {
			foreach (VariableEffects::of($expr)->effects() as $effect) {
				$name = $effect->getName();
				if (
					$name !== null
					&& $effect->getPoint()->isEntry()
					&& $effect->getReason()->is(Reason::ARROW_FUNCTION)
				) {
					$fields['use:' . $name] = $this->flatten(
						$state,
						[$state['v'][$name] ?? [self::NONE => true], $state['e'][$name] ?? null],
					);
				}
			}
		}

		$state['f'][$closure] = $fields;

		return $closure;
	}

	/**
	 * The closure a first-class callable or a partial application creates, holding its receiver and the arguments given.
	 *
	 * @param State $state
	 */
	private function callable(array &$state, CallLike $node, Call $call): string
	{
		$fields = [];
		if ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
			$fields['this'] = $this->flatten($state, $this->evaluate($node->var, $state));
		} elseif ($node instanceof FuncCall && $node->name instanceof Expr) {
			$fields['callee'] = $this->flatten($state, $this->evaluate($node->name, $state));
		} elseif (
			$node instanceof StaticCall
			&& $node->class instanceof Name
			&& in_array($node->class->toLowerString(), ['self', 'static', 'parent'], true)
		) {
			$fields['this'] = [LocalObject::THIS => true];
		}

		foreach ($call->getArguments() as $position => $arg) {
			$fields['argument:' . $position] = $this->flatten($state, $this->evaluate($arg->value, $state));
		}

		$closure = $this->fresh($state, LocalObject::CLOSURE, $node);
		$state['f'][$closure] = $fields;

		return $closure;
	}

	/**
	 * The objects of a value, its array's elements included: those it keeps in a place whose structure the facts do
	 * not follow are escaped (an object read back from there is one of unknown identity).
	 *
	 * @param State $state
	 * @param Value $value
	 * @return Set
	 */
	private function flatten(array &$state, array $value, bool $nested = false): array
	{
		$ids = $value[0];
		if ($value[1] === null) {
			return $ids;
		}

		$items = [];
		foreach ($value[1] as $held) {
			$items += $held;
		}

		unset($items[self::UNKNOWN]);
		if ($nested || $items !== []) {
			$this->escape($state, $items, Tier::POSSIBLE, null);
		}

		return $ids + $items;
	}

	/**
	 * @param State $state
	 * @param Set $ids
	 * @return Set
	 */
	private function materialized(array &$state, array $ids, Node $node): array
	{
		if (isset($ids[self::UNKNOWN])) {
			unset($ids[self::UNKNOWN]);
			$ids[$this->fresh($state, LocalObject::OPAQUE, $node, 'item')] = true;
		}

		return $ids;
	}

	/**
	 * @param State $state
	 */
	private function external(array &$state, string $kind, string $name): string
	{
		$id = $kind . ':' . $name;
		$this->meta[$id] = [$kind, null, $name, null];
		$state['x'][$id] = Tier::CERTAIN;

		return $id;
	}

	/**
	 * @param State $state
	 */
	private function fresh(
		array &$state,
		string $kind,
		Node $node,
		string $extra = '',
		?CallPayload $payload = null
	): string
	{
		$key = $kind . "\0" . spl_object_id($node) . "\0" . $extra;
		$site = $this->sites[$key] ??= count($this->sites);
		$id = $kind . '#' . $site;
		$this->meta[$id] ??= [$kind, $node, $extra !== '' ? $extra : null, $payload];
		if ($this->recording) {
			$this->created[$id][$this->position] = Tier::CERTAIN;
		}

		if (self::mentions($state, $id)) {
			self::rename($state, $id, $id . '*');
		}

		if (!in_array(
			$kind,
			[LocalObject::NEW, LocalObject::CLONE, LocalObject::COPY, LocalObject::CHILD, LocalObject::FRESH_RESULT, LocalObject::CLOSURE],
			true,
		)) {
			$state['x'][$id] = Tier::CERTAIN;
		}

		return $id;
	}

	private function event(string $kind, string $id, Node $node, int $modification, Reason $reason): void
	{
		if (!$this->recording || $id === self::NONE || $id === self::UNKNOWN) {
			return;
		}

		$key = $kind . '|' . $id . '|' . spl_object_id($node);
		$this->events[$key] ??= [$kind, $id, $node, $reason, []];
		$known = $this->events[$key][4][$this->position] ?? null;
		$this->events[$key][4][$this->position] = $known === null ? $modification : Tier::join($known, $modification);
	}

	/**
	 * @param State $state
	 */
	private static function mentions(array $state, string $id): bool
	{
		if (isset($state['f'][$id]) || isset($state['k'][$id])) {
			return true;
		}

		foreach (['v', 'c', 'p'] as $part) {
			foreach ($state[$part] as $set) {
				if (isset($set[$id])) {
					return true;
				}
			}
		}

		foreach ($state['s'] as [$ids, $items]) {
			if (isset($ids[$id])) {
				return true;
			}

			foreach ($items ?? [] as $set) {
				if (isset($set[$id])) {
					return true;
				}
			}
		}

		foreach ($state['e'] as $items) {
			foreach ($items as $set) {
				if (isset($set[$id])) {
					return true;
				}
			}
		}

		foreach ($state['f'] as $fields) {
			foreach ($fields as $set) {
				if (isset($set[$id])) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param State $state
	 */
	private static function rename(array &$state, string $from, string $to): void
	{
		$present = self::mentions($state, $to);
		foreach ($state['v'] as $key => $set) {
			$state['v'][$key] = self::renamed($set, $from, $to);
		}

		foreach ($state['c'] as $key => $set) {
			$state['c'][$key] = self::renamed($set, $from, $to);
		}

		foreach ($state['s'] as $key => [$ids, $items]) {
			$state['s'][$key] = [self::renamed($ids, $from, $to), $items !== null ? self::renamedItems(
				$items,
				$from,
				$to,
			) : null];
		}

		foreach ($state['e'] as $key => $items) {
			$state['e'][$key] = self::renamedItems($items, $from, $to);
		}

		foreach ($state['f'] as $key => $fields) {
			$state['f'][$key] = self::renamedItems($fields, $from, $to);
		}

		if (isset($state['f'][$from])) {
			$state['f'][$to] = isset($state['f'][$to])
				? self::joinFields($state['f'][$to], $state['f'][$from])
				: $state['f'][$from];
			unset($state['f'][$from]);
		}

		if (isset($state['k'][$from])) {
			$state['k'][$to] = ($state['k'][$to] ?? []) + $state['k'][$from];
			unset($state['k'][$from]);
		}

		if (isset($state['x'][$from]) || isset($state['x'][$to])) {
			$escaped = isset($state['x'][$from], $state['x'][$to])
				? min($state['x'][$from], $state['x'][$to])
				: ($present ? Tier::POSSIBLE : $state['x'][$from] ?? Tier::POSSIBLE);
			$state['x'][$to] = $escaped;
			unset($state['x'][$from]);
		}

		foreach ($state['p'] as $name => $fields) {
			$renamed = [];
			foreach ($fields as $field => $_) {
				$renamed[strpos($field, $from . "\0") === 0 ? $to . substr($field, strlen($from)) : $field] = true;
			}

			$state['p'][$name] = $renamed;
		}
	}

	/**
	 * @param Set $set
	 * @return Set
	 */
	private static function renamed(array $set, string $from, string $to): array
	{
		if (isset($set[$from])) {
			unset($set[$from]);
			$set[$to] = true;
		}

		return $set;
	}

	/**
	 * @param array<string, Set> $items
	 * @return array<string, Set>
	 */
	private static function renamedItems(array $items, string $from, string $to): array
	{
		foreach ($items as $key => $set) {
			$items[$key] = self::renamed($set, $from, $to);
		}

		return $items;
	}

	/**
	 * @param State $a
	 * @param State $b
	 * @return State
	 */
	private static function join(array $a, array $b): array
	{
		if ($a === $b) {
			return $a;
		}

		$joined = $a;
		foreach ($b['v'] as $name => $set) {
			$joined['v'][$name] = ($a['v'][$name] ?? [self::NONE => true]) + $set;
		}

		foreach ($a['v'] as $name => $set) {
			if (!isset($b['v'][$name])) {
				$joined['v'][$name][self::NONE] = true;
			}
		}

		$joined['e'] = [];
		foreach ($a['e'] as $name => $items) {
			if (isset($b['e'][$name])) {
				$joined['e'][$name] = self::joinItems($items, $b['e'][$name]);
			} elseif (!isset($b['v'][$name])) {
				$joined['e'][$name] = $items;
			}
		}

		foreach ($b['e'] as $name => $items) {
			if (!isset($a['e'][$name]) && !isset($a['v'][$name])) {
				$joined['e'][$name] = $items;
			}
		}

		foreach ($b['f'] + $a['f'] as $id => $_) {
			$joined['f'][$id] = self::joinFields($a['f'][$id] ?? [], $b['f'][$id] ?? []);
		}

		$joined['x'] = self::joinTiers($a['x'], $b['x']);
		$joined['g'] = [];
		foreach ($a['g'] + $b['g'] as $name => $_) {
			$joined['g'][$name] = self::joinTiers($a['g'][$name] ?? [], $b['g'][$name] ?? []);
		}

		$joined['b'] = $a['b'] + $b['b'];
		foreach (['p', 'c', 'k'] as $part) {
			foreach ($b[$part] as $key => $set) {
				$joined[$part][$key] = ($a[$part][$key] ?? []) + $set;
			}
		}

		foreach ($b['s'] as $key => [$ids, $items]) {
			$known = $a['s'][$key] ?? null;
			$joined['s'][$key] = $known === null
				? [$ids, $items]
				: [$known[0] + $ids, $known[1] !== null && $items !== null ? self::joinItems($known[1], $items) : null];
		}

		return $joined;
	}

	/**
	 * @param array<string, int> $a
	 * @param array<string, int> $b
	 * @return array<string, int> CERTAIN where both are, POSSIBLE where either is
	 */
	private static function joinTiers(array $a, array $b): array
	{
		$joined = [];
		foreach ($a + $b as $key => $_) {
			$mine = $a[$key] ?? null;
			$theirs = $b[$key] ?? null;
			$joined[$key] = $mine !== null && $mine === $theirs ? $mine : Tier::POSSIBLE;
		}

		return $joined;
	}

	/**
	 * @param array<string, Set> $a
	 * @param array<string, Set> $b
	 * @return array<string, Set>
	 */
	private static function joinItems(array $a, array $b): array
	{
		$joined = [];
		foreach ($a + $b as $key => $_) {
			$joined[$key] = ($a[$key] ?? [self::NONE => true]) + ($b[$key] ?? [self::NONE => true]);
		}

		return $joined;
	}

	/**
	 * @param array<string, Set> $a
	 * @param array<string, Set> $b
	 * @return array<string, Set>
	 */
	private static function joinFields(array $a, array $b): array
	{
		$joined = [];
		foreach ($a + $b as $key => $_) {
			$joined[$key] = ($a[$key] ?? [self::UNKNOWN => true]) + ($b[$key] ?? [self::UNKNOWN => true]);
		}

		return $joined;
	}

	/**
	 * @param Set $ids
	 * @return Set
	 */
	public static function objectsOf(array $ids): array
	{
		unset($ids[self::NONE], $ids[self::UNKNOWN]);

		return $ids;
	}

	public static function isSummary(string $id): bool
	{
		return substr($id, -1) === '*';
	}

	public static function base(string $id): string
	{
		return self::isSummary($id) ? substr($id, 0, -1) : $id;
	}

	private static function literalKey(Expr $key): ?string
	{
		if ($key instanceof String_ || $key instanceof Int_) {
			return (string) $key->value;
		}

		return null;
	}

}
