<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class Handlers
{

	/** @var list<callable> */
	public array $onChange = [];

	/** @var mixed */
	public $named;

	public function appendingByValue(): void
	{
		$traced = new Traced();
		$this->onChange[] = function () use ($traced): void {
			mark('byValue', $traced);
		};
		$traced = $this->named;
	}

	public function appendingByReference(): void
	{
		$traced = new Traced();
		$this->onChange[] = function () use (&$traced): void {
			mark('byReference', $traced);
		};
		$traced = $this->named;
	}

	public function appendingBesideAReference(): void
	{
		$traced = new Traced();
		$reference = &$traced;
		$this->onChange[] = function () use ($traced): void {
			mark('besideAReference', $traced);
		};
		$traced = $this->named;
		$reference = null;
	}

	public function appendingBesideAGoto(): void
	{
		$traced = new Traced();
		$this->onChange[] = function () use ($traced): void {
			mark('besideAGoto', $traced);
		};
		goto end;
		end:
		$traced = $this->named;
	}

	public function appendingInAClosure(): void
	{
		$traced = new Traced();
		$append = function () use ($traced): void {
			$this->onChange[] = function () use ($traced): void {
				mark('inAClosure', $traced);
			};
		};
		$traced = $this->named;
		$append();
	}

}
