<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ScopeFacts;
use OriPhpstan\Trace\Facts\ScopeFeed;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function implode;
use function sprintf;

/**
 * Feeds a trait method's facts from PHPStan's walk of it in each class using it (a shallow clone of the method per
 * class) and reports, at the end of each walk, whether the clone got the facts of the first and what they answer, joined
 * and in the context of each class walked so far.
 *
 * @implements Rule<Node>
 */
final class TraitContextsProbeRule implements Rule
{

	private ScopeFeed $feed;

	private ?VariableEffects $facts = null;

	private ?VariableEffects $first = null;

	/** @var array<string, array{VariableEffects, Echo_|null}> */
	private array $contexts = [];

	public function __construct(ScopeFeed $feed)
	{
		$this->feed = $feed;
	}

	public function getNodeType(): string
	{
		return Node::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($node instanceof FileNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			$this->first = null;
			$this->contexts = [];

			return [];
		}

		if ($node instanceof InClassMethodNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			$this->facts = $scope->isInTrait() ? VariableEffects::of($node->getOriginalNode()) : null;
			$this->first ??= $this->facts;

			return [];
		}

		if ($this->facts === null) {
			return [];
		}

		$facts = $this->facts;
		$this->feed->feed($node, $scope, $facts);
		if (!$node instanceof MethodReturnStatementsNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			return [];
		}

		$this->facts = null;
		$echo = (new NodeFinder())->findFirstInstanceOf($node->getClassMethod()->stmts ?? [], Echo_::class);
		$class = $scope->getClassReflection() !== null ? $scope->getClassReflection()->getName() : '?';
		$writes = [];
		$own = [];
		if ($echo !== null && $echo->exprs[0] instanceof Variable) {
			$writes = self::writes($facts->scope(), $echo->exprs[0]);
			$context = $facts->scope()->inContext($class);
			$own = $context !== null ? self::writes($context, $echo->exprs[0]) : ['none'];
		}

		$this->contexts[$class] = [$facts, $echo];
		$views = [];
		foreach ($this->contexts as $name => [$known, $knownEcho]) {
			$view = $known->scope()->inContext($name);
			if ($view !== null && $knownEcho !== null && $knownEcho->exprs[0] instanceof Variable) {
				$views[] = $name . ' ' . implode(' ', self::writes($view, $knownEcho->exprs[0]));
			}
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'in %s: %s facts, complete in %s, $x %s, in its context %s, digest %s; contexts: %s',
				$class,
				$facts === $this->first ? 'the same' : 'other',
				implode(' ', $facts->scope()->completedContexts()),
				implode(' ', $writes),
				implode(' ', $own),
				$facts->scope()->digest(),
				implode(', ', $views),
			))->identifier('probe.trait')->line($node->getClassMethod()->getStartLine())->build(),
		];
	}

	/**
	 * @return list<string>
	 */
	private static function writes(ScopeFacts $scope, Variable $variable): array
	{
		$writes = [];
		foreach ($scope->flow(false)->reachingWrites($variable, 'x')->getWrites() as $write) {
			$effect = $write->getEffect();
			$writes[] = ($effect !== null ? $effect->getKind() . '@' . $effect->getPoint()->getLine() : 'undefined')
				. ' ' . ($write->getTier() === Tier::CERTAIN ? 'certain' : 'possible');
		}

		return $writes;
	}

}
