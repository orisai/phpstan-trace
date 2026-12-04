<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ScopePass;
use OriPhpstan\Trace\Facts\ScopeWalk;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Facts\VariableEffectsBuilder;
use PhpParser\Node;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\InFunctionNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_reverse;
use function count;
use function sprintf;

/**
 * Records PHPStan's walk of each function and replays it, in its order and reversed, as the walk a ScopePass runs over
 * fresh facts of the function: both complete the body and its closure and agree on every answer.
 *
 * @implements Rule<Node>
 */
final class ScopePassProbeRule implements Rule
{

	private ScopePass $pass;

	/** @var list<array{Node, Scope}> */
	private array $walked = [];

	public function __construct(ScopePass $pass)
	{
		$this->pass = $pass;
	}

	public function getNodeType(): string
	{
		return Node::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($node instanceof InFunctionNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			$this->walked = [];

			return [];
		}

		$this->walked[] = [$node, $scope];
		if (!$node instanceof FunctionReturnStatementsNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			return [];
		}

		$function = $node->getFunction();
		$answers = [];
		foreach ([$this->walked, array_reverse($this->walked)] as $order) {
			$facts = VariableEffectsBuilder::build($function, null);
			$walk = new class ($order) implements ScopeWalk {

				/** @var list<array{Node, Scope}> */
				private array $order;

				/**
				 * @param list<array{Node, Scope}> $order
				 */
				public function __construct(array $order)
				{
					$this->order = $order;
				}

				public function walk(callable $visit): array
				{
					foreach ($this->order as [$node, $scope]) {
						$visit($node, $scope);
					}

					return ['dependency.php'];
				}

			};
			$fed = ScopePass::fed();
			$dependencies = $this->pass->run($facts, $walk);
			$answers[] = sprintf(
				'%s, %d nodes fed of %d walked',
				$dependencies === ['dependency.php'] ? 'dependencies' : 'no dependencies',
				ScopePass::fed() - $fed,
				count($order),
			);
			$closure = (new NodeFinder())->findFirstInstanceOf($function->stmts, Closure::class);
			$closureFacts = null;
			foreach ($facts->declarations() as $declaration) {
				if ($declaration->getNode() === $closure) {
					$closureFacts = $declaration->effects();
				}
			}

			$echo = (new NodeFinder())->findFirstInstanceOf($function->stmts, Echo_::class);
			$answers[] = sprintf(
				'complete %s, closure %s, $x %d writes, digest %s',
				$facts->scope()->isComplete() ? 'yes' : 'no',
				$closureFacts !== null && $closureFacts->scope()->isComplete() ? 'complete' : 'incomplete',
				$echo !== null ? count($facts->scope()->flow()->reachingWrites($echo, 'x')->getWrites()) : -1,
				$facts->scope()->digest() === $this->digestOf($closureFacts) ? 'closure' : 'body',
			);
			$answers[] = $facts->scope()->digest();
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'%s; %s; orders %s',
				$answers[1],
				$answers[0],
				$answers[2] === $answers[5] && $answers[1] === $answers[4] ? 'agree' : 'differ',
			))->identifier('probe.pass')->line($function->getStartLine())->build(),
		];
	}

	private function digestOf(?VariableEffects $facts): string
	{
		return $facts !== null ? $facts->scope()->digest() : '';
	}

}
