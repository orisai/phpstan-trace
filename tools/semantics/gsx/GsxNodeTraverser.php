<?php declare(strict_types = 1);

final class GsxNodeTraverser extends PhpParser\NodeTraverser
{

	public function traverse(array $nodes): array
	{
		$caller = Gsx::caller([self::class, PhpParser\NodeTraverser::class]);
		Gsx::call('traverser:' . $caller);
		$counter = new GsxCountingVisitor();
		$this->addVisitor($counter);
		try {
			return parent::traverse($nodes);
		} finally {
			$this->removeVisitor($counter);
			Gsx::walk($caller, $counter->count);
		}
	}

}
