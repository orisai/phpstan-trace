<?php declare(strict_types = 1);

final class GsxNodeFinder extends PhpParser\NodeFinder
{

	private const SKIP = [
		self::class,
		PhpParser\NodeFinder::class,
		'OriPhpstan\Nette\Forms\Inference\SyntaxMemo',
		'OriPhpstan\Trace\Summary\BodyNodes',
	];

	public function find($nodes, callable $filter): array
	{
		$caller = Gsx::caller(self::SKIP);
		Gsx::call('finder:' . $caller);
		$visited = 0;
		$result = parent::find($nodes, static function ($node) use ($filter, &$visited): bool {
			$visited++;

			return $filter($node);
		});
		Gsx::walk($caller, $visited);

		return $result;
	}

	public function findFirst($nodes, callable $filter): ?PhpParser\Node
	{
		$caller = Gsx::caller(self::SKIP);
		Gsx::call('finder:' . $caller);
		$visited = 0;
		$result = parent::findFirst($nodes, static function ($node) use ($filter, &$visited): bool {
			$visited++;

			return $filter($node);
		});
		Gsx::walk($caller, $visited);

		return $result;
	}

}
