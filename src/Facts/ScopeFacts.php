<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use function ksort;
use function md5;
use function spl_object_id;
use function sprintf;

// The scope tier of a body's facts (the sketch's ScopeSink): what a PHPStan walk the consumer already runs knows and the
// syntax cannot, fed per call (its callee resolved, whether it returns, which arguments it reads and writes) and per
// condition (always true or false), kept with the body's facts and released with them. The answers depend only on what
// was fed, never on the order: an answer fed twice joins with itself, and two answers that disagree join to POSSIBLE
// with a reason. Feeding only refines what the syntax tier left POSSIBLE; a CERTAIN or NEVER syntax-tier effect stays.
// Nothing fed: the answers are the syntax tier's. Anything stored from these answers keys on isScoped() and digest().
final class ScopeFacts
{

	private VariableEffects $facts;

	/** @var array<int, array{CallLike, CallScope}> */
	private array $calls = [];

	/** @var array<int, array{Expr, int}> */
	private array $conditions = [];

	/** @var array<int, Call>|null */
	private ?array $callsByNode = null;

	private ?string $digest = null;

	/** @var array{string, list<VariableEffect>}|null */
	private ?array $effects = null;

	/** @var array{string, ControlFlow}|null */
	private ?array $flow = null;

	public function __construct(VariableEffects $facts)
	{
		$this->facts = $facts;
	}

	// The call site of the body at the node, null when the node is none (or one of a function-like it declares).
	public function callOf(Node $node): ?Call
	{
		if ($this->callsByNode === null) {
			$this->callsByNode = [];
			foreach ($this->facts->calls() as $call) {
				$this->callsByNode[spl_object_id($call->getNode())] = $call;
			}
		}

		$call = $this->callsByNode[spl_object_id($node)] ?? null;

		return $call !== null && $call->getNode() === $node ? $call : null;
	}

	public function feedCall(Call $call, CallScope $scope): void
	{
		if ($this->callOf($call->getNode()) !== $call) {
			throw new LogicException('The call is not of the body.');
		}

		$id = spl_object_id($call->getNode());
		$known = $this->calls[$id][1] ?? null;
		$joined = $known !== null ? $known->join($scope) : $scope;
		if ($joined !== $known) {
			$this->calls[$id] = [$call->getNode(), $joined];
			$this->digest = null;
		}
	}

	public function knowsCondition(Expr $condition): bool
	{
		return $this->facts->flow()->knows($condition);
	}

	// A condition of the body the scope decides: always true (CERTAIN) or always false (NEVER). Kept and digested; the
	// flow does not use it yet (step 5: dead arms and loop conditions).
	public function feedCondition(Expr $condition, bool $value): void
	{
		if (!$this->knowsCondition($condition)) {
			throw new LogicException('The condition is not of the body.');
		}

		$id = spl_object_id($condition);
		$tier = $value ? Tier::CERTAIN : Tier::NEVER;
		$known = $this->conditions[$id][1] ?? null;
		$joined = $known !== null ? Tier::join($known, $tier) : $tier;
		if ($joined !== $known) {
			$this->conditions[$id] = [$condition, $joined];
			$this->digest = null;
		}
	}

	public function callAt(Node $call): ?CallScope
	{
		$known = $this->calls[spl_object_id($call)] ?? null;

		return $known !== null && $known[0] === $call ? $known[1] : null;
	}

	// CERTAIN: always true, NEVER: always false, POSSIBLE: either (or the feeds disagreed), null: nothing fed.
	public function conditionAt(Expr $condition): ?int
	{
		$known = $this->conditions[spl_object_id($condition)] ?? null;

		return $known !== null && $known[0] === $condition ? $known[1] : null;
	}

	public function isScoped(): bool
	{
		return $this->calls !== [] || $this->conditions !== [];
	}

	// What was fed, by the nodes' positions in their file: part of every key of what is stored from these answers.
	public function digest(): string
	{
		if ($this->digest !== null) {
			return $this->digest;
		}

		$parts = [];
		foreach ($this->calls as [$node, $scope]) {
			$parts[self::position($node)] = 'call ' . $scope->key();
		}

		foreach ($this->conditions as [$node, $tier]) {
			$parts[self::position($node)] = 'condition ' . $tier;
		}

		ksort($parts);
		$text = '';
		foreach ($parts as $position => $part) {
			$text .= $position . ' ' . $part . "\n";
		}

		return $this->digest = md5($text);
	}

	// The body's effects as the scope tier knows them, in the same order: a by-reference argument's read and write
	// resolved where a call was fed (a promised write is a WRITE, a by-value parameter writes NEVER and reads
	// CERTAIN, a by-reference one does not read).

	/**
	 * @return list<VariableEffect>
	 */
	public function effects(): array
	{
		$digest = $this->digest();
		if ($this->effects !== null && $this->effects[0] === $digest) {
			return $this->effects[1];
		}

		$effects = $this->facts->effects();
		foreach ($this->facts->argumentEffects() as $index => [$call, $position]) {
			$effect = $effects[$index];
			$argument = $this->callAt($call) !== null ? $this->callAt($call)->getArgument($position) : null;
			if ($argument === null || $effect->getTier() !== Tier::POSSIBLE) {
				continue;
			}

			if ($effect->getKind() === VariableEffect::READ) {
				$effects[$index] = $effect->withScope(VariableEffect::READ, $argument->getRead());
			} elseif ($effect->getKind() === VariableEffect::MAY_WRITE && $argument->getWrite() === Tier::CERTAIN) {
				$effects[$index] = $effect->withScope(VariableEffect::WRITE, Tier::CERTAIN);
			} else {
				$effects[$index] = $effect->withScope($effect->getKind(), $argument->getWrite());
			}
		}

		/** @var list<VariableEffect> $scoped */
		$scoped = $effects;
		$this->effects = [$digest, $scoped];

		return $scoped;
	}

	// The order the body runs its effects in at the scope tier: the scoped effects, and a call that never returns ends
	// its path (a stopping point of its own).
	public function flow(): ControlFlow
	{
		$digest = $this->digest();
		if ($this->flow !== null && $this->flow[0] === $digest) {
			return $this->flow[1];
		}

		$never = [];
		foreach ($this->calls as [$node, $scope]) {
			if ($scope->neverReturns()) {
				$never[] = $node;
			}
		}

		$flow = $this->facts->scopedFlow($this->effects(), $never);
		$this->flow = [$digest, $flow];

		return $flow;
	}

	private static function position(Node $node): string
	{
		return sprintf('%010d:%010d:%s', $node->getStartFilePos(), $node->getEndFilePos(), $node->getType());
	}

}
