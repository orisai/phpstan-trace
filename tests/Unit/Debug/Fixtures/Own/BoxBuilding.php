<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;
use function OriPhpstan\Trace\Testing\dumpTrace;

final class BoxBuilding
{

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

	/** @box-taped */
	private function taped(Box $box): void
	{
		$box->label('never read');
	}

	private function wrap(Box $box): void
	{
		$box->label('wrapped');
	}

}
