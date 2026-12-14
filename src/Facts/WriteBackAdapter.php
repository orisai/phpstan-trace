<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PHPStan\Node\VariableAssignNode;

/**
 * The one place the core reads PHPStan's virtual assignment node (`VariableAssignNode`, outside PHPStan's backward
 * compatibility promise): after a call, PHPStan writes each argument it writes back through one, whose variable is the
 * argument's own node. No public API says which arguments PHPStan wrote back (docs/internals/general-semantics.md).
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
