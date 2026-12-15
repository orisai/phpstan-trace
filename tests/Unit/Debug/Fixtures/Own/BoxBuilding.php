<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use ArrayObject;
use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;
use function OriPhpstan\Trace\Testing\dumpTrace;

final class BoxBuilding
{

	private Box $kept;

	public function build(bool $big, bool $broken): void
	{
		$box = new Box();
		$box->fill();
		if ($big) {
			$this->taped($box);
		}

		$box->skip();
		$this->wrap($box);
		if ($broken) {
			$box->label('broken');
			$copy = clone $box;
		}

		dumpTrace($box);
	}

	public function notTraced(Box $given): void
	{
		$text = 'text';
		dumpTrace($text);
		dumpTrace(new self());
		dumpTrace($given);
	}

	public function more(bool $early, ArrayObject $other): Box
	{
		$other->count();
		$box = new Box();
		$box->undeclared();
		$box->onFill();
		unknownFunction($box);
		$magic = $box->magic;
		foreach ($box->items as $item) {
			$box->label($item);
		}

		$this->kept->label('kept');
		$kept = $this->kept;
		$box->leak($early);
		foreach ($box->list() as $listed) {
			$box->label($listed);
		}

		(new BoxBuilding())->notTraced($box);
		$this->kept->fill();
		$filled = $box->fill($this);
		(new ArrayObject())->count();
		$this->kept->onFill[] = static function (): void {
		};
		$handlers = new ArrayObject();
		$handlers->onCount = static function (): void {
		};
		$handlers->count();
		$wrapper = new ArrayObject();
		$wrapper->box = $box;
		$box->fill($wrapper);
		$this->ends($box, $early);
		include __DIR__ . '/missing.php';
		dumpTrace($box);
		dumpTrace($filled);

		return $box;
	}

	public function bound(Box $given): void
	{
		$given->label('bound');
		dumpTrace($given);
	}

	/** @box-taped */
	private function taped(Box $box): void
	{
		$box->label('never read');
	}

	private function ends(Box $box, bool $early): void
	{
		if ($early) {
			return;
		}

		return;
		$box->label('unreachable');
	}

	private function wrap(Box $box): void
	{
		$box->label('wrapped');
	}

	public function contracted(BoxContract $contract): void
	{
		$box = new Box();
		$contract->handle($box);
		dumpTrace($box);
	}

	public function chained(BoxContract $contract): void
	{
		$box = new Box();
		$contract->pass($box)->handle($box);
		dumpTrace($box);
	}

	public function passedTwice(BoxContract $contract): void
	{
		$box = new Box();
		$contract->pass($box)->pass($box);
		dumpTrace($box);
	}

}
