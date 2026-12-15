<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;
use function OriPhpstan\Trace\Testing\dumpTrace;

/** Sixteen calls of sixteen calls of sixteen calls enter more bodies than one trace does (Composer::MAX_BODY_ENTRIES). */
final class SpendingBuilder
{

	public function build(): void
	{
		$qb = new QueryBuilder();
		$qb->select('a');
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$this->first($qb);
		$qb->orderBy('last');
		dumpTrace($qb);
	}

	public function box(): void
	{
		$box = new Box();
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$this->boxFirst($box);
		$box->label('last');
		dumpTrace($box);
	}

	private function first(QueryBuilder $qb): void
	{
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
		$this->second($qb);
	}

	private function second(QueryBuilder $qb): void
	{
		$qb->where('a');
		$qb->where('b');
		$qb->where('c');
		$qb->where('d');
		$qb->where('e');
		$qb->where('f');
		$qb->where('g');
		$qb->where('h');
		$qb->where('i');
		$qb->where('j');
		$qb->where('k');
		$qb->where('l');
		$qb->where('m');
		$qb->where('n');
		$qb->where('o');
		$qb->where('p');
	}

	private function boxFirst(Box $box): void
	{
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
		$this->boxSecond($box);
	}

	private function boxSecond(Box $box): void
	{
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
		$this->boxThird($box);
	}

	private function boxThird(Box $box): void
	{
		$box->label('third');
	}

}
