<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use ArrayObject;
use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;
use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\QueryFactory;
use function OriPhpstan\Trace\Testing\dumpTrace;
use function Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\makeAnything;
use function Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\makeQuery;
use function Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own\narrowQuery;

class NeutralBuilding
{

	private QueryBuilder $held;

	private QueryContract $contract;

	public function vendor(Box $box): void
	{
		$box->fill();
		dumpTrace($box);
	}

	public function itself(): void
	{
		$this->held->where('held');
		dumpTrace($this);
	}

	/**
	 * @param list<QueryBuilder> $list
	 * @param \NoSuchClass $ghost
	 */
	public function returned(QueryFactory $factory, int $kind, array $list, $ghost): ArrayObject
	{
		$qb = $factory->create();
		$name = $factory->name();
		$other = QueryFactory::make();
		$made = makeQuery();
		$own = self::build();
		$any = makeAnything();
		$none = nope();
		if (true) {
			$qb->where('always');
		}

		switch ($kind) {
			default:
				$qb->where('default');
				break;
			case 1:
				$qb->where('one');
		}

		foreach ($list as $item) {
			$count = 1;
			$qb->orderBy('leaf');
		}

		foreach ($list as $item) {
			foreach ($list as $inner) {
				$qb->orderBy('nested');
			}
		}

		foreach ($list as $item) {
			if ($kind === 2) {
				$qb->orderBy('branch');
			}
		}

		QueryHelper::narrow($qb);
		QueryHelper::narrow(...[$qb]);
		QueryHelper::narrowAll($qb, 'extra');
		narrowQuery($qb);
		while ($kind > 0) {
			while ($kind > 1) {
				$qb->orderBy('while');
			}
		}

		$this->contract->apply($qb);
		$generated = self::generate($qb);
		$missing = $this->missingMethod();
		$ghostly = new \NoSuchThing();
		$where = $qb->where(...);
		$unknown = $this->undeclared;
		dumpTrace($qb);
		dumpTrace($other);
		dumpTrace($made);
		dumpTrace($own);
		dumpTrace($list[0]);
		dumpTrace($ghost);

		return new ArrayObject();
	}

	public function unreachable(): void
	{
		$qb = new QueryBuilder();
		switch ($qb->getSql()) {
			default:
				$qb->where('only');
		}

		$this->fail();
		dumpTrace($qb);
	}

	public function exposesOthers(): void
	{
		$other = new ArrayObject();
		include __DIR__ . '/missing.php';
		$qb = new QueryBuilder();
		dumpTrace($qb);
	}

	/**
	 * @return mixed
	 */
	public function __get(string $name)
	{
		return null;
	}

	public function returnsAnother(): \ArrayObject
	{
		$qb = new QueryBuilder();
		dumpTrace($qb);
		$other = new \ArrayObject();
		$other->held = new \ArrayObject();

		return $other;
	}

	private function fail(): void
	{
		throw new \RuntimeException();
	}

	/**
	 * @return iterable<int>
	 */
	private static function generate(QueryBuilder $qb): iterable
	{
		$qb->where('generated');

		yield 1;
	}

	private static function build(): QueryBuilder
	{
		return new QueryBuilder();
	}

}
