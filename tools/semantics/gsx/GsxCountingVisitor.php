<?php declare(strict_types = 1);

final class GsxCountingVisitor extends PhpParser\NodeVisitorAbstract
{

	public int $count = 0;

	public function enterNode(PhpParser\Node $node)
	{
		$this->count++;

		return null;
	}

}
