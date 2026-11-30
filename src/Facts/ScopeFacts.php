<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Variable;
use function array_keys;
use function implode;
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
// An answer is a function of what was fed when it is asked: a query made while the consumer's walk is still inside the
// body sees the calls and conditions the walk has not reached yet at the syntax tier (sound: never more certain than
// the truth, possibly less precise than after the walk). Feeding the whole body first and asking after the walk ended
// (complete(), isComplete()) gives the body's full scope tier.
final class ScopeFacts
{

	private VariableEffects $facts;

	/** @var array<int, array{CallLike, CallScope}> */
	private array $calls = [];

	/** @var array<int, array{Expr, int}> */
	private array $conditions = [];

	/** @var array<int, array<int, true>> call node => the positions of the arguments a walk wrote back */
	private array $writeBacks = [];

	/** @var array<int, CallLike> call node => the call, of the write-backs fed before their call */
	private array $writeBackNodes = [];

	/** @var array<int, Call>|null */
	private ?array $callsByNode = null;

	/** @var array<int, array{Call, int}>|null argument value node => its call and position */
	private ?array $argumentsByValue = null;

	private ?string $digest = null;

	private bool $complete = false;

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
		foreach ($this->writeBacks[$id] ?? [] as $position => $_) {
			$joined = $joined->withWrittenBack($position);
		}

		if ($joined !== $known) {
			$this->calls[$id] = [$call->getNode(), $joined];
			$this->digest = null;
		}
	}

	// PHPStan's walk wrote the variable passed as an argument back after its call (WriteBackAdapter); a variable that is
	// no argument of the body's calls (an assignment's, a foreach's) is not one and is ignored.
	public function feedWriteBack(Variable $value): void
	{
		if ($this->argumentsByValue === null) {
			$this->argumentsByValue = [];
			foreach ($this->facts->calls() as $call) {
				foreach ($call->getArguments() as $position => $arg) {
					$this->argumentsByValue[spl_object_id($arg->value)] = [$call, $position];
				}
			}
		}

		$argument = $this->argumentsByValue[spl_object_id($value)] ?? null;
		if ($argument === null || $argument[0]->getArguments()[$argument[1]]->value !== $value) {
			return;
		}

		[$call, $position] = $argument;
		$id = spl_object_id($call->getNode());
		if (isset($this->writeBacks[$id][$position])) {
			return;
		}

		$this->writeBacks[$id][$position] = true;
		$this->digest = null;
		if (isset($this->calls[$id])) {
			$this->calls[$id][1] = $this->calls[$id][1]->withWrittenBack($position);
		} else {
			$this->writeBackNodes[$id] = $call->getNode();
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

	// The consumer's walk of the body ended: every call and condition it reaches was fed. ScopeFeed marks it at PHPStan's
	// return statements node of a function, method, closure or property hook; a walk of a file's top level (or of an
	// arrow function) says it here. It changes no answer, it says the answers are the walk's last.
	public function complete(): void
	{
		$this->complete = true;
	}

	public function isComplete(): bool
	{
		return $this->complete;
	}

	public function isScoped(): bool
	{
		return $this->calls !== [] || $this->conditions !== [] || $this->writeBacks !== [];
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

		foreach ($this->writeBackNodes as $id => $node) {
			if (!isset($this->calls[$id])) {
				$parts[self::position($node)] = 'writeBack ' . implode(',', array_keys($this->writeBacks[$id]));
			}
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

		$defining = [];
		$effects = $this->effects();
		foreach ($this->facts->argumentEffects() as $index => [$call, $position]) {
			$argument = $this->callAt($call) !== null ? $this->callAt($call)->getArgument($position) : null;
			if (
				$argument !== null
				&& $argument->isByReference()
				&& $effects[$index]->getKind() === VariableEffect::MAY_WRITE
				&& $effects[$index]->getName() !== null
			) {
				$defining[$index] = true;
			}
		}

		$flow = $this->facts->scopedFlow($effects, $never, ['defining' => $defining]);
		$this->flow = [$digest, $flow];

		return $flow;
	}

	private static function position(Node $node): string
	{
		return sprintf('%010d:%010d:%s', $node->getStartFilePos(), $node->getEndFilePos(), $node->getType());
	}

}
