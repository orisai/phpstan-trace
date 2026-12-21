<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use Closure as PhpClosure;
use OriPhpstan\Trace\Facts\Declaration;
use OriPhpstan\Trace\Facts\ScopeFacts;
use OriPhpstan\Trace\Facts\ScopeFeed;
use OriPhpstan\Trace\Facts\ScopePass;
use OriPhpstan\Trace\Facts\ScopeWalks;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use function array_map;
use function basename;
use function get_class;
use function implode;

final class NodeScopeWalkTest extends PHPStanTestCase
{

	private const DIR = __DIR__ . '/Fixtures/ScopeWalk';

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		require_once self::DIR . '/Helper.php';
		require_once self::DIR . '/walked.php';
		require_once self::DIR . '/deferring.php';
	}

	public function testAMethodIsWalkedForItsClassAndItsWalkFedOnlyOnceKept(): void
	{
		$stmts = $this->parse('walked.php');
		$class = self::classLike($stmts, Class_::class, 'Walked');
		$method = $class->getMethod('run');
		self::assertNotNull($method);
		$facts = VariableEffects::of($method);
		$walk = $this->walks()->ofBody(self::DIR . '/walked.php', $method, $class);

		$observed = 0;
		$fed = ScopePass::fed();
		$stage = $this->pass()->stage($facts, $walk, null, static function () use (&$observed): void {
			$observed++;
		});
		self::assertNotNull($stage);
		self::assertSame(
			['Helper.php'],
			array_map(static fn (string $file): string => basename($file), $stage->dependencies()),
		);
		self::assertSame($observed, ScopePass::fed() - $fed);
		self::assertGreaterThan(20, $observed);
		self::assertFalse($facts->scope()->isScoped());
		self::assertFalse($facts->scope()->isComplete());

		self::assertSame(
			['Helper.php'],
			array_map(static fn (string $file): string => basename($file), $stage->keep()),
		);
		self::assertTrue($facts->scope()->isComplete(''));
		$if = (new NodeFinder())->findFirstInstanceOf($method->stmts ?? [], If_::class);
		self::assertNotNull($if);
		self::assertSame(Tier::NEVER, $facts->scope()->conditionAt($if->cond));
		$calls = (new NodeFinder())->findInstanceOf($method->stmts ?? [], MethodCall::class);
		$byValue = $facts->scope()->callAt($calls[0]);
		$byReference = $facts->scope()->callAt($calls[1]);
		$byValueArgument = $byValue !== null ? $byValue->getArgument(0) : null;
		$byReferenceArgument = $byReference !== null ? $byReference->getArgument(0) : null;
		self::assertNotNull($byValueArgument);
		self::assertNotNull($byReferenceArgument);
		self::assertSame(Tier::NEVER, $byValueArgument->getWrite());
		self::assertSame(Tier::CERTAIN, $byReferenceArgument->getWrite());

		$closure = (new NodeFinder())->findFirstInstanceOf($method->stmts ?? [], Closure::class);
		self::assertNotNull($closure);
		self::assertTrue(VariableEffects::of($closure)->scope()->isComplete(''));

		$digest = $facts->scope()->digest();
		$passes = ScopePass::passes();
		$fed = ScopePass::fed();
		$again = 0;
		self::assertSame(
			['Helper.php'],
			array_map(static fn (string $file): string => basename($file), $this->pass()->run($facts, $walk) ?? []),
		);
		self::assertNotNull($this->pass()->stage($facts, $walk, null, static function () use (&$again): void {
			$again++;
		}));
		self::assertSame($observed, $again);
		self::assertSame([$passes, $fed], [ScopePass::passes(), ScopePass::fed()]);
		self::assertSame($digest, $facts->scope()->digest());
	}

	public function testAStagedWalkNotKeptFeedsNothing(): void
	{
		$stmts = $this->parse('walked.php');
		$class = self::classLike($stmts, Class_::class, 'Walked');
		$method = $class->getMethod('run');
		self::assertNotNull($method);
		$facts = VariableEffects::of($method);

		self::assertNotNull(
			$this->pass()->stage($facts, $this->walks()->ofBody(self::DIR . '/walked.php', $method, $class)),
		);
		self::assertFalse($facts->scope()->isScoped());
		self::assertFalse($facts->scope()->isComplete());
	}

	public function testATraitMethodIsWalkedForTheUsingClassUnderItsAlias(): void
	{
		$stmts = $this->parse('walked.php');
		$trait = self::classLike($stmts, Trait_::class, 'Renamed');
		$method = $trait->getMethod('make');
		self::assertNotNull($method);
		$facts = VariableEffects::of($method);
		$names = [];
		$dependencies = $this->pass()->stage(
			$facts,
			$this->walks()->ofBody(self::DIR . '/walked.php', $method, $trait, 'ScopeWalkFixture\User'),
			'ScopeWalkFixture\User',
			static function (Node $node, Scope $scope) use (&$names): void {
				if ($node instanceof MethodReturnStatementsNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
					$names[] = $node->getClassMethod()->name->toString() . ' in ' . ($scope->isInTrait() ? 'trait' : 'class');
				}
			},
		);
		self::assertNotNull($dependencies);
		$dependencies->keep();
		self::assertSame(['built in trait'], $names);
		self::assertSame(['ScopeWalkFixture\User'], $facts->scope()->completedContexts());
	}

	public function testAFunctionAndAFileTopLevelAreWalked(): void
	{
		$stmts = $this->parse('walked.php');
		$function = (new NodeFinder())->findFirstInstanceOf($stmts, Function_::class);
		self::assertNotNull($function);
		self::assertSame([], $this->pass()->run(VariableEffects::of($function), $this->walks()->ofBody(
			self::DIR . '/walked.php',
			$function,
		)));
		self::assertTrue(VariableEffects::of($function)->scope()->isComplete());

		$nodes = [];
		$walked = $this->walks()->ofFile(self::DIR . '/script.php', $this->parse('script.php'))->walk(
			static function (Node $node) use (&$nodes): void {
				$nodes[get_class($node)] = true;
			},
		);
		self::assertSame([], $walked);
		self::assertArrayHasKey(If_::class, $nodes);
	}

	public function testATraitMethodKeepsTheScopeTierOfEachUsingClassApart(): void
	{
		$file = __DIR__ . '/Fixtures/ScopeFeed/Traits/UsersA.php';
		require_once $file;
		$stmts = $this->parseFile($file);
		$trait = self::classLike($stmts, Trait_::class, 'Runs');
		$method = $trait->getMethod('run');
		self::assertNotNull($method);
		$facts = VariableEffects::of($method);
		$echo = (new NodeFinder())->findFirstInstanceOf($method->stmts ?? [], Echo_::class);
		self::assertNotNull($echo);
		self::assertInstanceOf(Variable::class, $echo->exprs[0]);
		$echoed = $echo->exprs[0];
		$writes = static function (?ScopeFacts $scope) use ($echoed): string {
			if ($scope === null) {
				return 'none';
			}

			$writes = [];
			foreach ($scope->flow(false)->reachingWrites($echoed, 'x')->getWrites() as $write) {
				$effect = $write->getEffect();
				$writes[] = ($effect !== null ? $effect->getKind() . '@' . $effect->getPoint()->getLine() : 'undefined')
					. ($write->getTier() === Tier::CERTAIN ? '' : ' (maybe)');
			}

			return implode(', ', $writes);
		};
		$stage = function (string $class) use ($file, $method, $trait, $facts): void {
			$staged = $this->pass()->stage($facts, $this->walks()->ofBody($file, $method, $trait, $class), $class);
			self::assertNotNull($staged);
			$staged->keep();
		};

		self::assertNotNull($this->pass()->stage(
			$facts,
			$this->walks()->ofBody($file, $method, $trait, 'TraitContextsA\Ending'),
			'TraitContextsA\Ending',
		));
		self::assertSame('none', $writes($facts->scope()->inContext('TraitContextsA\Ending')), 'a stage not kept');

		$stage('TraitContextsA\Ending');
		self::assertSame('write@11', $writes($facts->scope()->inContext('TraitContextsA\Ending')));
		self::assertSame('write@11', $writes($facts->scope()), 'the join of the classes walked so far: one');
		self::assertSame('none', $writes($facts->scope()->inContext('TraitContextsA\Returning')));

		$stage('TraitContextsA\Returning');
		self::assertSame('write@10', $writes($facts->scope()->inContext('TraitContextsA\Returning')));
		self::assertSame('write@11', $writes($facts->scope()->inContext('TraitContextsA\Ending')), 'unchanged');
		self::assertSame('write@10 (maybe), mayWrite@11 (maybe)', $writes($facts->scope()));
		self::assertSame(['TraitContextsA\Ending', 'TraitContextsA\Returning'], $facts->scope()->completedContexts());
		self::assertNull($facts->scope()->inContext(''), 'a trait method has no context of its own');
	}

	public function testAFileTopLevelSharesItsFactsAndIsStagedAsABody(): void
	{
		$stmts = $this->parse('script.php');
		$facts = VariableEffects::ofStatements($stmts);
		self::assertSame($facts, VariableEffects::ofStatements($stmts), 'one set of facts per list');
		self::assertNotSame($facts, VariableEffects::ofStatements($this->parse('script.php')), 'another parse');

		$stage = $this->pass()->stage($facts, $this->walks()->ofFile(self::DIR . '/script.php', $stmts));
		self::assertNotNull($stage);
		self::assertFalse($facts->scope()->isComplete());
		$stage->keep();
		self::assertTrue($facts->scope()->isComplete(''));
		self::assertSame($facts->scope(), $facts->scope()->inContext(''));
		$if = (new NodeFinder())->findFirstInstanceOf($stmts, If_::class);
		self::assertNotNull($if);
		self::assertSame(Tier::NEVER, $facts->scope()->conditionAt($if->cond));
		self::assertTrue(self::getContainer()->getByType(ScopeFeed::class)->completeFile($stmts, $facts));
	}

	public function testThePositionsOfAFileBelongToTheFunctionLikesDeclaredAroundThem(): void
	{
		$stmts = $this->parse('walked.php');
		$facts = VariableEffects::ofStatements($stmts);
		$closure = (new NodeFinder())->findFirstInstanceOf($stmts, Closure::class);
		self::assertNotNull($closure);
		$inner = (new NodeFinder())->findFirstInstanceOf($closure->stmts, MethodCall::class);
		self::assertNotNull($inner);

		self::assertSame(
			['method run of Walked', 'closure'],
			array_map(
				static fn (Declaration $declaration): string => $declaration->getKind() === Declaration::METHOD
					&& $declaration->getClass() !== null
					&& $declaration->getClass()->name !== null
					&& $declaration->getNode() instanceof ClassMethod
					? 'method ' . $declaration->getNode()->name->toString() . ' of ' . $declaration->getClass()->name->toString()
					: $declaration->getKind(),
				$facts->declarationsAt($inner->getStartFilePos(), $inner->getEndFilePos()),
			),
		);
		self::assertSame([], $facts->declarationsAt(0, 1), 'the top level itself');
	}

	public function testAWalkPhpstanCannotRunWalksNothingWhole(): void
	{
		$stmts = $this->parse('walked.php');
		$class = self::classLike($stmts, Class_::class, 'Walked');
		$method = $class->getMethod('run');
		self::assertNotNull($method);
		$missing = new Class_('Missing');
		$missing->namespacedName = new FullyQualified('ScopeWalkFixture\Missing');
		$facts = VariableEffects::of($method);
		$walk = $this->walks()->ofBody(self::DIR . '/walked.php', $method, $missing);

		self::assertNull($walk->walk(static function (): void {
		}));
		self::assertNull($this->pass()->run($facts, $walk));
		self::assertFalse($facts->scope()->isComplete());
		self::assertCount(0, $walk->dependedOnClasses());
	}

	public function testAWalkAskedWhilePhpstanEvaluatesOnDemandVisitsTheBodyOfAClosureArgument(): void
	{
		$stmts = $this->parse('deferring.php');
		$class = self::classLike($stmts, Class_::class, 'Deferring');
		$method = $class->getMethod('run');
		self::assertNotNull($method);
		$walk = $this->walks()->ofBody(self::DIR . '/deferring.php', $method, $class);
		$calls = static function () use ($walk): array {
			$calls = [];
			self::assertNotNull($walk->walk(static function (Node $node) use (&$calls): void {
				if ($node instanceof MethodCall && $node->name instanceof Identifier) {
					$calls[] = $node->name->toString();
				}
			}));

			return $calls;
		};
		$resolver = self::getContainer()->getByType(NodeScopeResolver::class);
		$onDemand = PhpClosure::bind(static function (NodeScopeResolver $resolver, bool $on): bool {
			$was = $resolver->returnStoredExpressionResults;
			$resolver->returnStoredExpressionResults = $on;

			return $was;
		}, null, NodeScopeResolver::class);

		self::assertSame(['byValue', 'later'], $calls());
		$onDemand($resolver, true);
		try {
			$during = $calls();
		} finally {
			$after = $onDemand($resolver, false);
		}

		self::assertSame(['byValue', 'later'], $during);
		self::assertTrue($after, 'the evaluation goes on as it was');
	}

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

	/**
	 * @return array<Node\Stmt>
	 */
	private function parse(string $file): array
	{
		return $this->parseFile(self::DIR . '/' . $file);
	}

	/**
	 * @return array<Node\Stmt>
	 */
	private function parseFile(string $file): array
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);

		return $parser->parseFile($file);
	}

	/**
	 * @template T of ClassLike
	 * @param array<Node> $stmts
	 * @param class-string<T> $type
	 * @return T
	 */
	private static function classLike(array $stmts, string $type, string $name): ClassLike
	{
		foreach ((new NodeFinder())->findInstanceOf($stmts, $type) as $classLike) {
			if ($classLike->name !== null && $classLike->name->toString() === $name) {
				return $classLike;
			}
		}

		self::fail($name);
	}

	private function walks(): ScopeWalks
	{
		return self::getContainer()->getByType(ScopeWalks::class);
	}

	private function pass(): ScopePass
	{
		return self::getContainer()->getByType(ScopePass::class);
	}

}
