<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class LoopConditions
{

	public function conditionAfterEachRun(): void
	{
		$value = null;
		while ($this->more($value)) {
			$value = new Traced();
		}
	}

	public function conditionAfterAContinue(): void
	{
		$value = null;
		while ($this->more($value)) {
			$value = new Traced();
			continue;
		}
	}

	public function forStepAfterAContinue(): void
	{
		$value = null;
		for ($i = 0; $i < 3; $this->stepped($value)) {
			$value = new Traced();
			continue;
		}
	}

	public function whileTrueLeftByABreakOnly(): void
	{
		while (true) {
			if (known('a')) {
				break;
			}

			mark('body');
		}

		mark('after');
	}

	public function endlessForLeftByABreakOnly(): void
	{
		for (;;) {
			if (known('a')) {
				break;
			}

			mark('body');
		}

		mark('after');
	}

	public function doLoopLeftOnItsConditionFalse(): void
	{
		do {
			mark('body');
		} while (known('a'));

		if (known('a')) {
			mark('impossible');
		}
	}

	public function doLoopConditionAfterAContinue(): void
	{
		$value = null;
		do {
			$value = new Traced();
			continue;
		} while ($this->more($value));
	}

	/**
	 * @param mixed $value
	 */
	private function more($value): bool
	{
		mark('more', $value);

		return known('b');
	}

	/**
	 * @param mixed $value
	 */
	private function stepped($value): void
	{
		mark('stepped', $value);
	}

}
