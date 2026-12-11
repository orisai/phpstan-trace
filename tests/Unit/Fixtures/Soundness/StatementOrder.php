<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use LogicException;

final class StatementOrder
{

	public bool $flag = false;

	public function aCloneAfterAnEarlierCall(): void
	{
		$afterFirst = new Holder(new Traced());
		$pair = [$this->first(), clone $afterFirst];
		mark('after');
	}

	public function aCloneBeforeALaterCall(): void
	{
		$afterFirst = new Holder(new Traced());
		$pair = [clone $afterFirst, $this->first()];
		mark('after');
	}

	public function aCloneHandedToTheCall(): void
	{
		$afterFirst = new Holder(new Traced());
		$this->firstOf(clone $afterFirst);
		mark('after');
	}

	public function aCloneInAnArmNotTaken(): void
	{
		$unclonable = new Holder(new Traced());
		$copy = $this->flag ? clone $unclonable : null;
		mark('after');
	}

	public function anIncludeBeforeALaterCall(): void
	{
		$pair = [include __DIR__ . '/throwing.php', $this->first()];
		mark('after');
	}

	public function anAssignmentSeenByALaterOperand(): void
	{
		$this->pair($held = new Traced(), $this->seen($held));
	}

	public function anAssignmentInTheTakenArmOnly(): void
	{
		$held = null;
		$this->pair($this->flag && ($held = new Traced()), $this->seen($held));
	}

	public function aThrowInsideAnExpression(): void
	{
		$value = $this->maybe() ?? throw new LogicException();
		mark('after');
	}

	public function anExitInsideAnExpression(): void
	{
		$this->flag or exit;
		mark('after');
	}

	private function first(): int
	{
		mark('first');

		return 1;
	}

	private function firstOf(Holder $holder): void
	{
		mark('first');
	}

	/**
	 * @param mixed $value
	 */
	private function seen($value): void
	{
		mark('seen', $value);
	}

	/**
	 * @param mixed $a
	 * @param mixed $b
	 */
	private function pair($a, $b): void
	{
	}

	private function maybe(): ?int
	{
		return $this->flag ? 1 : null;
	}

}
