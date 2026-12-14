<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PHPStan\Node\VariableAssignNode;

/**
 * The one place the core reads PHPStan's internal virtual assignment node (`VariableAssignNode`), through which PHPStan
 * writes an argument back after its call; its variable is the argument's own node.
 *
 * @internal
 */
final class WriteBackAdapter
{

	private function __construct()
	{
	}

	public static function variableOf(Node $node): ?Variable
	{
		// @phpstan-ignore phpstanApi.class, phpstanApi.method
		return $node instanceof VariableAssignNode ? $node->getVariable() : null;
	}

}
