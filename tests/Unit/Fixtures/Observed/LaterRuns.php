<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Observed;

use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;

/** Callables handed to code the trace does not read. */
final class LaterRuns
{

	public int $changed = 0;

	public function callingACapture(object $unknown): void
	{
		$held = new Traced();
		$unknown->later(static function () use ($held): void {
			$held->run();
		});
	}

	public function writingACapture(object $unknown): void
	{
		$held = null;
		$unknown->later(static function () use (&$held): void {
			$held = new Traced();
		});
		$held = null;
	}

	public function callingACapturedCallable(object $unknown): void
	{
		$held = new Traced();
		$inner = static function () use ($held): void {
			$held->run();
		};
		$unknown->later(static function () use ($inner): void {
			$inner();
		});
	}

	public function capturingAScalar(object $unknown): void
	{
		$name = 'name';
		$unknown->later(static function (object $row) use ($name): void {
			$row->add($name);
		});
	}

	public function capturingAnUnknownObject(object $unknown): void
	{
		$unknown->later(static function () use ($unknown): void {
			$unknown->run();
		});
	}

	public function ownObject(object $unknown): void
	{
		$unknown->later(function (): void {
			$this->changed = 1;
		});
	}

	public function ownMethod(object $unknown): void
	{
		$unknown->later([$this, 'row']);
	}

	public function row(object $row): void
	{
		$row->add('rows', [$this, 'row']);
	}

	public function handsOverLargeCallables(object $unknown): void
	{
		$held = new Traced();
		$unknown->later(function () use ($held): void {
			$held->run();
			$this->deep1();
		});
		$unknown->later(function () use ($held): void {
			$held->run();
			$this->deep1();
		});
		$unknown->later(function () use ($held): void {
			$held->run();
			$this->deep1();
		});
	}

	public function certain(): void
	{
		mark('certain', new Traced());
	}

	private function deep1(): void
	{
		$this->deep2();
		$this->deep2();
	}

	private function deep2(): void
	{
		$this->deep3();
		$this->deep3();
	}

	private function deep3(): void
	{
		$this->deep4();
		$this->deep4();
	}

	private function deep4(): void
	{
		$this->deep5();
		$this->deep5();
	}

	private function deep5(): void
	{
		$this->deep6();
		$this->deep6();
	}

	private function deep6(): void
	{
		$this->deep7();
		$this->deep7();
	}

	private function deep7(): void
	{
		$this->deep8();
		$this->deep8();
	}

	private function deep8(): void
	{
		$this->deep9();
		$this->deep9();
	}

	private function deep9(): void
	{
		$this->changed++;
	}

}
