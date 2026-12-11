<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use Exception;
use LogicException;
use RuntimeException;
use Throwable;

final class CatchEntries
{

	public bool $flag = false;

	public function afterEachCall(): void
	{
		try {
			$this->first();
			$this->second();
		} catch (Throwable $e) {
			mark('caught');

			throw $e;
		}
	}

	public function afterAQuietStatement(): void
	{
		$held = new Traced();
		try {
			$held = null;
			$this->first();
		} catch (Throwable $e) {
			mark('caught', $held);

			throw $e;
		}
	}

	public function nothingThrows(): void
	{
		try {
			$quiet = 1;
			$other = 'two';
		} catch (Throwable $e) {
			mark('caught');
		}
	}

	public function aThrowableCatchTakesEveryPosition(): void
	{
		try {
			$this->first();
		} catch (Throwable $e) {
			mark('throwable');
		} catch (Exception $e) {
			mark('exception');
		}
	}

	public function aStatedThrowAtTheTryStart(): void
	{
		$unclonable = new Holder(new Traced());
		try {
			$clone = clone $unclonable;
		} catch (RuntimeException $e) {
			mark('runtime');
		} catch (LogicException $e) {
			mark('logic');
		}
	}

	public function nestedTries(): void
	{
		try {
			try {
				$this->first();
			} catch (LogicException $e) {
				mark('inner');
			}

			$this->second();
		} catch (Throwable $e) {
			mark('outer');

			throw $e;
		}
	}

	public function aPositionOfACatchThrowsThroughTheFinally(): void
	{
		try {
			try {
				$this->first();
			} catch (Throwable $e) {
				$this->second();
			} finally {
				mark('finally');
			}
		} catch (Throwable $e) {
			mark('outer');

			throw $e;
		}
	}

	public function aFinallyReturningSwallowsAPositionsThrow(): void
	{
		try {
			$this->first();
			$this->second();
		} finally {
			mark('finally');

			return;
		}
	}

	public function aFinallyAloneLetsAPositionsThrowGo(): void
	{
		try {
			$this->first();
		} finally {
			mark('finally');
		}
	}

	public function aLoopBreakingThroughAFinally(): void
	{
		try {
			foreach ([1, 2] as $item) {
				try {
					if ($this->flag) {
						break;
					}

					$this->first();
				} finally {
					mark('finally');
				}
			}

			$this->second();
		} catch (Throwable $e) {
			mark('caught');

			throw $e;
		}
	}

	public function manyPositions(): void
	{
		try {
			$this->first();
			$this->second();
			$this->first();
			$this->second();
			$this->first();
			$this->second();
			$this->first();
			$this->second();
		} catch (Throwable $e) {
			$this->handled();
		}
	}

	public function fewPartitions(): void
	{
		try {
			mark('m1');
			mark('m2');
			mark('m3');
		} catch (Throwable $e) {
			$this->handled();
		}
	}

	public function manyPartitions(): void
	{
		try {
			mark('m1');
			mark('m2');
			mark('m3');
			mark('m4');
			mark('m5');
			mark('m6');
			mark('m7');
			mark('m8');
			mark('m9');
			mark('m10');
			mark('m11');
			mark('m12');
		} catch (Throwable $e) {
			$this->handled();
		}
	}

	public function aCalleesPositions(): void
	{
		try {
			$this->threeMarks();
		} catch (Throwable $e) {
			$this->handled();
		}
	}

	public function aCalleesPositionsPastItsOwnTry(): void
	{
		try {
			$this->threeMarksInATry();
		} catch (Throwable $e) {
			$this->handled();
		}
	}

	public function aCalleesPositionsWithNoTryOpen(): void
	{
		$this->threeMarksInATry();
		$this->handled();
	}

	private function first(): void
	{
		mark('first');
	}

	private function second(): void
	{
		mark('second');
	}

	private function threeMarks(): void
	{
		mark('m1');
		mark('m2');
		mark('m3');
	}

	private function threeMarksInATry(): void
	{
		try {
			$this->threeMarks();
		} finally {
			mark('finally');
		}
	}

	private function handled(): void
	{
		mark('handled');
	}

}
