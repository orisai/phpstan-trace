<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use LogicException;

final class PositionedAssignments
{

	public bool $flag = false;

	public ?Traced $held = null;

	public function aStatementsOwnAssignment(): void
	{
		$a = $this->first();
	}

	public function aLocalBeforeALaterCall(): void
	{
		$this->pair($a = new Traced(), $this->seen($a));
	}

	public function aPropertyBeforeALaterCall(): void
	{
		$this->pair($this->held = new Traced(), $this->first());
	}

	public function anAssignmentAfterACall(): void
	{
		$this->pair($this->first(), $a = new Traced());
	}

	public function theRootOfASplitStatement(): void
	{
		$b = $this->pair($a = new Traced(), $this->first());
	}

	public function nestedAssignments(): void
	{
		$this->pair($a = $b = new Traced(), $this->first());
	}

	public function nestedAssignmentsCompletedByTheLeaf(): void
	{
		$a = $b = new Traced();
	}

	public function anAssignmentInAnArm(): void
	{
		$this->pair($this->flag && ($a = new Traced()), $this->first());
	}

	public function anAssignmentInALoopCondition(): void
	{
		while ($this->check($a = $this->first())) {
			mark('body');
		}
	}

	public function anAssignmentInALoopStep(): void
	{
		for ($i = 0; $this->check($i); $i = $this->first()) {
			mark('body');
		}
	}

	public function aCallBeforeAnAssignment(): void
	{
		$this->pair($this->render(), $a = new Traced());
	}

	public function aCallAfterAnAssignment(): void
	{
		$this->pair($a = new Traced(), $this->render());
	}

	public function aCallOfAStatementNotSplit(): void
	{
		$a = $this->pair($this->render());
	}

	public function aThrowingPositionBetweenTwoAssignments(): void
	{
		try {
			$this->pair($a = $this->first(), $this->throwing(), $b = $this->second());
		} catch (LogicException $e) {
			$c = 0;
		}
	}

	private function first(): int
	{
		mark('first');

		return 1;
	}

	private function render(): int
	{
		return 0;
	}

	private function second(): int
	{
		mark('second');

		return 2;
	}

	private function throwing(): int
	{
		if ($this->flag) {
			throw new LogicException();
		}

		return 0;
	}

	/**
	 * @param mixed $value
	 */
	private function check($value): bool
	{
		return $this->flag;
	}

	/**
	 * @param mixed $value
	 */
	private function seen($value): int
	{
		mark('seen', $value);

		return 0;
	}

	/**
	 * @param mixed ...$values
	 */
	private function pair(...$values): ?int
	{
		return null;
	}

}
