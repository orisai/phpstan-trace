<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures;

final class DeclaredReceivers
{

	private DeclaredTarget $property;

	public function __construct(DeclaredTarget $property)
	{
		$this->property = $property;
	}

	/**
	 * @param mixed $untyped
	 * @param DeclaredTarget $documented
	 */
	public function cases(DeclaredTarget $param, $untyped, $documented, ?DeclaredTarget $nullable): void
	{
		$once = new DeclaredTarget();
		$twice = new DeclaredTarget();
		$twice = $untyped;
		$chained = $param->next();
		$static = DeclaredTarget::make();
		$byReference = new DeclaredTarget();
		$capture = static function () use (&$byReference): void {
		};
		$fromLocal = $once->next();
		[$listed] = [new DeclaredTarget()];
		$kept = new DeclaredTarget();
		self::keep($kept);
		$this->keepToo($kept);
		new self($kept);
		spl_object_id($kept);
		$replaced = new DeclaredTarget();
		self::replace($replaced);
		$unread = new DeclaredTarget();
		undeclaredFunction($unread);
		$caught = new DeclaredTarget();
		try {
			$caught->next();
		} catch (\Throwable $caught) {
		}

		$copy = clone $once;

		self::probe(
			$param,
			$untyped,
			$documented,
			$nullable,
			$once,
			$twice,
			$chained,
			$static,
			$byReference,
			$fromLocal,
			$listed,
			$this->property,
			$this->property->next(),
			new DeclaredTarget(),
			$unknown,
			$kept,
			$replaced,
			$unread,
			$caught,
			$copy,
			clone $param,
		);
	}

	private static function probe(?object ...$values): void
	{
	}

	private static function keep(DeclaredTarget $kept): void
	{
	}

	private function keepToo(DeclaredTarget $kept): void
	{
	}

	private static function replace(DeclaredTarget &$replaced): void
	{
		$replaced = new DeclaredTarget();
	}

}
