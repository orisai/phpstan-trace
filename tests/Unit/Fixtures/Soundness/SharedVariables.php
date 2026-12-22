<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class SharedVariables
{

	/** @var mixed */
	public $named;

	public function runTwice(): void
	{
		$closure = $this->remembering();
		$closure();
		mark('between');
		$closure();
	}

	public function writtenByAnother(): void
	{
		[$write, $read] = $this->writingAndReading();
		$read();
		mark('between');
		$write();
		$read();
	}

	public function writtenThroughAnAlias(): void
	{
		[$write, $read] = $this->writingAndReadingAnAlias();
		$write();
		$read();
	}

	public function writtenByANestedClosure(): void
	{
		$value = $this->named;
		$create = function () use (&$value): callable {
			return function () use (&$value): void {
				$value = new Traced();
			};
		};
		$write = $create();
		mark('before', $value);
		$write();
		mark('after', $value);
	}

	public function readByANestedClosure(): void
	{
		$value = $this->named;
		$create = function () use (&$value): callable {
			return function () use (&$value): void {
				mark('nested', $value);
			};
		};
		$read = $create();
		$value = new Traced();
		$read();
	}

	public function writtenByANestedClosureOfAFrameThatReturned(): void
	{
		[$create, $read] = $this->creatingAndReading();
		$write = $create();
		$write();
		$read();
	}

	public function writtenWhileTheFrameRuns(): void
	{
		$value = $this->named;
		$alias = &$value;
		$write = function () use (&$value): void {
			$value = new Traced();
		};
		$write();
		mark('value', $value);
		mark('alias', $alias);
	}

	public function writtenByAnArgument(): void
	{
		$value = $this->named;
		$alias = &$value;
		$this->fill($value);
		mark('value', $value);
		mark('alias', $alias);
	}

	public function anotherVariable(): void
	{
		[$write, $read] = $this->writingAndReadingAnother();
		$write();
		$read();
	}

	/**
	 * @param mixed $value
	 */
	private function fill(&$value): void
	{
		$value = new Traced();
	}

	private function remembering(): callable
	{
		$last = null;

		return function () use (&$last): void {
			mark('last', $last);
			$last = new Traced();
		};
	}

	/**
	 * @return array{callable, callable}
	 */
	private function writingAndReading(): array
	{
		$value = $this->named;
		$write = function () use (&$value): void {
			$value = new Traced();
		};
		$read = function () use (&$value): void {
			mark('read', $value);
		};

		return [$write, $read];
	}

	/**
	 * @return array{callable, callable}
	 */
	private function writingAndReadingAnAlias(): array
	{
		$value = $this->named;
		$alias = &$value;
		$write = function () use (&$alias): void {
			$alias = new Traced();
		};
		$read = function () use (&$value): void {
			mark('read', $value);
		};

		return [$write, $read];
	}

	/**
	 * @return array{callable, callable}
	 */
	private function writingAndReadingAnother(): array
	{
		$value = $this->named;
		$other = $this->named;
		$write = function () use (&$other): void {
			$other = new Traced();
		};
		$read = function () use (&$value): void {
			mark('read', $value);
		};

		return [$write, $read];
	}

	/**
	 * @return array{callable, callable}
	 */
	private function creatingAndReading(): array
	{
		$value = $this->named;
		$create = function () use (&$value): callable {
			return function () use (&$value): void {
				$value = new Traced();
			};
		};
		$read = function () use (&$value): void {
			mark('read', $value);
		};

		return [$create, $read];
	}

}
