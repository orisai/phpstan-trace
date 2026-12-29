<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function array_diff_key;
use function array_fill_keys;
use function array_keys;
use function array_pop;
use function count;

/**
 * The questions the stores of one analysis are computing, shared by them: a question asked again while it is open, or
 * while another question of its cycle is open, is cut and its asker gets no answer.
 */
final class OpenQuestions
{

	private const CYCLE = "\0cycle";

	/** @var array<int, string> */
	private array $keys = [];

	/** @var array<int, bool> */
	private array $questions = [];

	/** @var array<int, bool> */
	private array $guards = [];

	/** @var array<string, list<int>> */
	private array $guardOpen = [];

	/** @var array<int, array<string, true>> */
	private array $tainted = [];

	/** @var array<string, true> */
	private array $lastTaint = [];

	/** @var array<int, array<string, bool>> */
	private array $consulted = [];

	/** @var array<string, int> */
	private array $open = [];

	/** @var array<string, string> */
	private array $cycleOf = [];

	/** @var array<string, list<string>> */
	private array $cycles = [];

	/** @var array<int, array<string, true>> */
	private array $cutBeneath = [];

	/** @var array<string, true> */
	private array $lastCut = [];

	/** @var array<string, true> */
	private array $lastRaised = [];

	private int $cuts = 0;

	private int $generation = 0;

	private int $cyclesGrown = 0;

	/** @var array<int, array<string, bool>> every key a frame and those beneath it read, true for a question asked */
	private array $reached = [];

	/** @var array<int, array<string, true>> every guard a frame and those beneath it read with no question in between */
	private array $reachedGuards = [];

	/** @var array<int, int> */
	private array $grownAt = [];

	/** @var array<string, array<string, false>> the keys read by the answers of this generation something was cut beneath */
	private array $reachedBy = [];

	/** @var array<string, bool>|null */
	private ?array $lastReached = null;

	/** @var array<string, true> */
	private array $lastReachedGuards = [];

	private ?int $lastGeneration = null;

	/** @var array<string, int> */
	private array $computations = [];

	/** A value no store and no memo served, computed by the store of that kind: a run with every store kept computes none. */
	public function computing(string $kind): void
	{
		$this->computations[$kind] = ($this->computations[$kind] ?? 0) + 1;
	}

	/**
	 * @return array<string, int>
	 */
	public function computations(): array
	{
		return $this->computations;
	}

	/** Whether the question is cut here: asked again while it is open, or while a question of its cycle is open. */
	public function ask(string $key): bool
	{
		$at = $this->cutAt($key);
		$top = count($this->keys) - 1;
		if ($top >= 0) {
			$this->consulted[$top][$key] = $at !== null;
			$this->reached[$top][$key] = true;
		}

		if ($at === null) {
			if ($top >= 0 && isset($this->reachedBy[$key])) {
				$this->reached[$top] += $this->reachedBy[$key];
			}

			return false;
		}

		$this->cuts++;
		if ($top >= 0) {
			$this->cutBeneath[$top][$key] = true;
		}

		$this->close($key, $at, $top);

		return true;
	}

	/** The questions open from the position on are one cycle with the question cut beneath them. */
	private function close(string $key, int $at, int $top): void
	{
		$members = [$key => true];
		for ($i = $at; $i <= $top; $i++) {
			if ($this->questions[$i]) {
				$members[$this->keys[$i]] = true;
			}
		}

		if (count($members) > 1 && $this->join(array_keys($members))) {
			for ($i = $at; $i <= $top; $i++) {
				$this->tainted[$i][self::CYCLE] = true;
			}
		}
	}

	/**
	 * Whether the guarded computation re-enters itself here with no question asked since it was entered: then it is cut,
	 * for itself only, and every frame above it is provisional for as long as the guard is open.
	 */
	public function guard(string $key): bool
	{
		$at = $this->guardCutAt($key);
		$top = count($this->keys) - 1;
		if ($top >= 0) {
			$this->reachedGuards[$top][$key] = true;
		}

		if ($at === null) {
			return false;
		}

		$this->cuts++;
		$this->cutBeneath[$top][$key] = true;
		for ($i = $at + 1; $i <= $top; $i++) {
			$this->tainted[$i][$key] = true;
		}

		return true;
	}

	public function enterGuard(string $key): void
	{
		$this->enter($key, false);
		$at = count($this->keys) - 1;
		$this->guardOpen[$key][] = $at;
		$this->guards[$at] = true;
	}

	/** Whether the question would be cut here; records no cut. */
	public function isCut(string $key): bool
	{
		$top = count($this->keys) - 1;
		if ($top >= 0) {
			$this->reached[$top][$key] ??= false;
			$this->reachedGuards[$top][$key] = true;
		}

		return $this->cutAt($key) !== null || $this->guardCutAt($key) !== null;
	}

	/**
	 * Whether each question and guard is cut here as given, for a store asking whether it may give what it keeps: records
	 * nothing.
	 *
	 * @param array<string, bool> $cut
	 */
	public function areCutAs(array $cut): bool
	{
		foreach ($cut as $key => $isCut) {
			if (($this->cutAt($key) !== null || $this->guardCutAt($key) !== null) !== $isCut) {
				return false;
			}
		}

		return true;
	}

	public function enter(string $key, bool $question = true): void
	{
		$at = count($this->keys);
		if ($question) {
			$this->open[$key] = $at;
		}

		$this->keys[$at] = $key;
		$this->questions[$at] = $question;
		$this->guards[$at] = false;
		$this->tainted[$at] = [];
		$this->consulted[$at] = [];
		$this->cutBeneath[$at] = [];
		$this->reached[$at] = [];
		$this->reachedGuards[$at] = [];
		$this->grownAt[$at] = $this->cyclesGrown;
	}

	/**
	 * Whether what the frame computed is the answer any asker gets (not provisional), and the questions it asked itself
	 * with whether each was cut.
	 *
	 * @return array{bool, array<string, bool>}
	 */
	public function leave(): array
	{
		$top = count($this->keys) - 1;
		if ($top < 0) {
			return [true, []];
		}

		$key = $this->keys[$top];
		$reached = $this->reached[$top];
		$reachedGuards = $this->reachedGuards[$top];
		$grew = $this->grownAt[$top] !== $this->cyclesGrown;
		$tainted = $this->tainted[$top];
		$question = $this->questions[$top];
		$own = $question || $this->guards[$top];
		if ($this->guards[$top]) {
			unset($tainted[$this->keys[$top]]);
		}

		$consulted = $this->consulted[$top];
		$this->lastCut = $this->cutBeneath[$top];
		$this->lastTaint = $tainted;
		unset($this->cutBeneath[$top]);
		$this->lastRaised = [];
		if ($top > 0) {
			$up = $this->lastCut;
			if ($own) {
				unset($up[$this->keys[$top]]);
			}

			$this->lastRaised = array_diff_key($up, $this->cutBeneath[$top - 1]);
			$this->cutBeneath[$top - 1] += $up;
		}

		if ($this->questions[$top]) {
			unset($this->open[$this->keys[$top]]);
		} elseif ($this->guards[$top]) {
			array_pop($this->guardOpen[$this->keys[$top]]);
			if ($this->guardOpen[$this->keys[$top]] === []) {
				unset($this->guardOpen[$this->keys[$top]]);
			}
		}

		unset(
			$this->keys[$top],
			$this->questions[$top],
			$this->guards[$top],
			$this->tainted[$top],
			$this->consulted[$top],
			$this->reached[$top],
			$this->reachedGuards[$top],
			$this->grownAt[$top],
		);
		$this->lastReached = $grew ? null : $reached;
		$this->lastReachedGuards = $reachedGuards;
		$this->lastGeneration = isset($tainted[self::CYCLE]) ? $this->generation : null;
		if ($top === 0) {
			$this->generation++;
			$this->reachedBy = [];
		} else {
			$this->reached[$top - 1] = self::joined($this->reached[$top - 1], $reached);
			if (!$question) {
				$this->reachedGuards[$top - 1] += $reachedGuards;
			}

			if ($tainted !== []) {
				$this->tainted[$top - 1] += $tainted;
			}

			if ($question && ($tainted !== [] || $this->lastCut !== [])) {
				$this->reachedBy[$key] = array_fill_keys(array_keys($reached), false);
			}
		}

		return [$tainted === [], $consulted];
	}

	/**
	 * The questions cut inside the frame left last, its nested frames included (a nested question cut only inside its own
	 * frame left out).
	 *
	 * @return list<string>
	 */
	public function lastCut(): array
	{
		return array_keys($this->lastCut);
	}

	/**
	 * Whether the value of the frame left last is the answer of its key for every asker in every order, so a store may
	 * keep it across runs: not provisional, and nothing cut beneath it but the frame's own question.
	 */
	public function lastStorable(?string $own = null): bool
	{
		if ($this->lastTaint !== []) {
			return false;
		}

		foreach ($this->lastCut as $key => $_) {
			if ($key !== $own) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The cuts leaving the frame left last added to the open frame, which it had not met before.
	 *
	 * @return list<string>
	 */
	public function lastRaised(): array
	{
		return array_keys($this->lastRaised);
	}

	/**
	 * Takes the questions of a completed cycle, cut while a member was computed, as no cut of the open frame's own: the
	 * member's answer is the same whoever asks first.
	 *
	 * @param list<string> $keys only what leaving the member raised (lastRaised()), never a cut the open frame met itself
	 */
	public function absorb(array $keys): void
	{
		$top = count($this->keys) - 1;
		foreach ($top >= 0 ? $keys : [] as $key) {
			unset($this->cutBeneath[$top][$key]);
		}
	}

	/**
	 * Computes as if no question were open, the cycles known; the frames open here record nothing of it, and the
	 * generation of what they computed before ends here.
	 *
	 * @template T
	 * @param callable(): T $compute
	 * @return T
	 */
	public function detached(callable $compute)
	{
		$saved = [
			$this->keys,
			$this->questions,
			$this->guards,
			$this->guardOpen,
			$this->tainted,
			$this->consulted,
			$this->open,
			$this->cutBeneath,
			$this->reached,
			$this->reachedGuards,
			$this->grownAt,
		];
		$this->keys = $this->questions = $this->guards = $this->guardOpen = [];
		$this->tainted = $this->consulted = $this->open = $this->cutBeneath = [];
		$this->reached = $this->reachedGuards = $this->grownAt = [];
		try {
			return $compute();
		} finally {
			[
				$this->keys,
				$this->questions,
				$this->guards,
				$this->guardOpen,
				$this->tainted,
				$this->consulted,
				$this->open,
				$this->cutBeneath,
				$this->reached,
				$this->reachedGuards,
				$this->grownAt,
			] = $saved;
			$this->lastCut = $this->lastTaint = $this->lastRaised = [];
			$this->lastReached = null;
			$this->reachedBy = [];
			$this->generation++;
		}
	}

	/**
	 * Records that the open frame reuses an answer computed with these questions cut: it depends on them as if it had cut
	 * them itself.
	 *
	 * @param list<string> $cut
	 */
	public function reuse(array $cut): void
	{
		$top = count($this->keys) - 1;
		if ($top < 0) {
			return;
		}

		foreach ($cut as $key) {
			$this->cutBeneath[$top][$key] = true;
			$this->reached[$top][$key] ??= false;
			$this->reachedGuards[$top][$key] = true;
		}
	}

	/**
	 * Why the frame left last is provisional: a cycle, or the guards open beneath it that were cut above them.
	 *
	 * @return list<string> empty when it is not provisional
	 */
	public function lastTaint(): array
	{
		return array_keys($this->lastTaint);
	}

	/**
	 * Makes what the open frame computes provisional, for the reasons of a provisional value it reused.
	 *
	 * @param list<string> $reasons
	 */
	public function taint(array $reasons = [self::CYCLE]): void
	{
		$top = count($this->keys) - 1;
		foreach ($top >= 0 ? $reasons : [] as $reason) {
			$this->tainted[$top][$reason] = true;
		}
	}

	/**
	 * A value of a frame of the open questions, computed once more where it came out provisional with no question open,
	 * or for a cycle no question open here is one of; the second value is the answer whatever it is.
	 *
	 * @template T
	 * @param callable(): array{T, bool} $attempt
	 * @param string|null $question the question the value answers, null for a value answering none
	 * @return T
	 */
	public function settling(callable $attempt, ?string $question = null)
	{
		$top = count($this->keys) - 1;
		$open = $top < 0 ? null : $this->recordsOf($top);
		[$value, $provisional] = $attempt();
		if (!$provisional) {
			return $value;
		}

		if ($open === null) {
			[$value] = $attempt();
		} elseif ($question !== null && $this->lastTaint() === [self::CYCLE] && $this->cutAt($question) === null) {
			// The open frame records only the second computation, and no value of the first is reused in it.
			[
				$this->tainted[$top],
				$this->consulted[$top],
				$this->cutBeneath[$top],
				$this->reached[$top],
				$this->reachedGuards[$top],
			] = $open;
			$this->reachedBy = [];
			$this->generation++;
			[$value] = $attempt();
		}

		return $value;
	}

	/**
	 * @return array{array<string, true>, array<string, bool>, array<string, true>, array<string, bool>, array<string, true>}
	 */
	private function recordsOf(int $frame): array
	{
		return [
			$this->tainted[$frame],
			$this->consulted[$frame],
			$this->cutBeneath[$frame],
			$this->reached[$frame],
			$this->reachedGuards[$frame],
		];
	}

	/**
	 * Whether a provisional value made so for these reasons may still be reused within its generation: every guard among
	 * them is open, so it would be cut again.
	 *
	 * @param list<string> $reasons
	 */
	public function valid(array $reasons): bool
	{
		foreach ($reasons as $reason) {
			if ($reason !== self::CYCLE && !isset($this->guardOpen[$reason])) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The questions of the question's cycle, itself included.
	 *
	 * @return list<string>
	 */
	public function cycleMembers(string $key): array
	{
		$cycle = $this->cycleOf[$key] ?? null;

		return $cycle === null ? [$key] : $this->cycles[$cycle];
	}

	public function isIdle(): bool
	{
		return $this->keys === [];
	}

	/** How many questions were cut so far. */
	public function cuts(): int
	{
		return $this->cuts;
	}

	/** Changes each time no question is open any more: a provisional answer is valid within one generation. */
	public function generation(): int
	{
		return $this->generation;
	}

	/**
	 * What decided the cuts in the frame left last: the questions and guards asked for in it and the frames beneath, with
	 * whether each is cut around it, and how many cycles they form. Null where a cycle grew in it.
	 */
	public function lastConditions(): ?QuestionConditions
	{
		if ($this->lastReached === null) {
			return null;
		}

		$cut = [];
		foreach ($this->lastReached as $key => $_) {
			$cut[$key] = $this->cutAt($key) !== null;
		}

		$guards = [];
		foreach ($this->lastReachedGuards as $key => $_) {
			$guards[$key] = $this->guardCutAt($key) !== null;
		}

		return new QuestionConditions(
			$cut,
			$guards,
			$this->lastReached,
			$this->cyclesAmong($cut),
			$this->lastGeneration,
		);
	}

	/** Whether a value computed under the conditions is the value computed here. */
	public function holds(QuestionConditions $conditions): bool
	{
		if ($conditions->getGeneration() !== null && $conditions->getGeneration() !== $this->generation) {
			return false;
		}

		$cut = $conditions->getCut();
		foreach ($cut as $key => $isCut) {
			if (($this->cutAt($key) !== null) !== $isCut) {
				return false;
			}
		}

		foreach ($conditions->getGuards() as $key => $isCut) {
			if (($this->guardCutAt($key) !== null) !== $isCut) {
				return false;
			}
		}

		return $this->cyclesAmong($cut) === $conditions->getCycles();
	}

	/**
	 * Records in the open frame what computing the value there would: what it asked for, and the cycle each question cut
	 * around it closes.
	 */
	public function assume(QuestionConditions $conditions): void
	{
		$top = count($this->keys) - 1;
		if ($top < 0) {
			return;
		}

		foreach ($conditions->getGuards() as $key => $_) {
			$this->reachedGuards[$top][$key] = true;
		}

		foreach ($conditions->getCut() as $key => $isCut) {
			$asked = $conditions->isAsked($key);
			$this->reached[$top][$key] = $asked || ($this->reached[$top][$key] ?? false);
			$at = $isCut && $asked ? $this->cutAt($key) : null;
			if ($at !== null) {
				$this->close($key, $at, $top);
			}
		}
	}

	/**
	 * @param array<string, bool> $reached
	 * @param array<string, bool> $beneath
	 * @return array<string, bool>
	 */
	private static function joined(array $reached, array $beneath): array
	{
		foreach ($beneath as $key => $asked) {
			if ($asked || !isset($reached[$key])) {
				$reached[$key] = $asked;
			}
		}

		return $reached;
	}

	/**
	 * @param array<string, bool> $keys
	 */
	private function cyclesAmong(array $keys): int
	{
		$cycles = [];
		foreach ($keys as $key => $_) {
			if (isset($this->cycleOf[$key])) {
				$cycles[$this->cycleOf[$key]] = true;
			} else {
				$cycles["\0" . $key] = true;
			}
		}

		return count($cycles);
	}

	private function guardCutAt(string $key): ?int
	{
		$open = $this->guardOpen[$key] ?? [];
		if ($open === []) {
			return null;
		}

		$at = $open[count($open) - 1];
		for ($i = $at + 1, $top = count($this->keys) - 1; $i <= $top; $i++) {
			if ($this->questions[$i]) {
				return null;
			}
		}

		return $at;
	}

	private function cutAt(string $key): ?int
	{
		if (isset($this->open[$key])) {
			return $this->open[$key];
		}

		$cycle = $this->cycleOf[$key] ?? null;
		if ($cycle === null) {
			return null;
		}

		$at = null;
		foreach ($this->cycles[$cycle] as $member) {
			if (isset($this->open[$member]) && ($at === null || $this->open[$member] < $at)) {
				$at = $this->open[$member];
			}
		}

		return $at;
	}

	/**
	 * @param list<string> $keys
	 * @return bool whether the cycle is new or grew
	 */
	private function join(array $keys): bool
	{
		$target = null;
		foreach ($keys as $key) {
			if (isset($this->cycleOf[$key])) {
				$target = $this->cycleOf[$key];

				break;
			}
		}

		$target ??= $keys[0];
		$this->cycles[$target] ??= [];
		$grew = false;
		foreach ($keys as $key) {
			$cycle = $this->cycleOf[$key] ?? null;
			if ($cycle === $target) {
				continue;
			}

			$grew = true;
			foreach ($cycle === null ? [$key] : $this->cycles[$cycle] as $member) {
				$this->cycleOf[$member] = $target;
				$this->cycles[$target][] = $member;
			}

			if ($cycle !== null) {
				unset($this->cycles[$cycle]);
			}
		}

		$this->cyclesGrown += $grew ? 1 : 0;

		return $grew;
	}

}
