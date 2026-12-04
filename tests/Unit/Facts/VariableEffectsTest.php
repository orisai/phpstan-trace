<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;
use function array_map;
use function file_get_contents;
use function sprintf;

final class VariableEffectsTest extends TestCase
{

	public function testAnAssignmentReadsItsValueThenWrites(): void
	{
		self::assertSame(
			['@0 write $b certain parameter', '@1 read $b certain value', '@2 write $a certain assign'],
			self::effects('Constructs', 'assign'),
		);
	}

	public function testAnOperatorAssignmentUpdates(): void
	{
		self::assertSame(
			['@1 update $a certain assignOperator:Concat', '@2 update $c certain assignOperator:Plus'],
			self::effects('Constructs', 'operator'),
		);
	}

	public function testACoalescingAssignmentReadsGuardedAndMayWrite(): void
	{
		self::assertSame(
			[
				'@0 write $b certain parameter',
				'@1 guardedRead $a certain assignOperator:Coalesce',
				'@2 read $b certain value',
				'@1 write $a possible assignOperator:Coalesce',
				'@3 writeThrough $o possible assignOperator:Coalesce',
			],
			self::effects('Constructs', 'coalesceAssign'),
		);
	}

	public function testAnOffsetWriteWritesThroughTheLocal(): void
	{
		self::assertSame(
			['@0 write $e certain parameter', '@1 read $e certain value', '@2 writeThrough $a certain assign'],
			self::effects('Constructs', 'offsetWrite'),
		);
	}

	public function testAPropertyWriteWritesThroughTheLocalHoldingTheObject(): void
	{
		self::assertSame(
			[
				'@0 write $o certain parameter',
				'@0 write $e certain parameter',
				'@1 read $e certain value',
				'@2 writeThrough $o certain assign',
				'@3 read $e certain value',
				'@4 writeThrough $this certain assign',
			],
			self::effects('Constructs', 'propertyWrite'),
		);
	}

	public function testAListWritesEachTargetAndReadsWhatItsPlacesAreComputedFrom(): void
	{
		self::assertSame(
			[
				'@0 write $e certain parameter',
				'@0 write $i certain parameter',
				'@1 read $e certain value',
				'@2 write $a certain list',
				'@2 write $b certain list',
				'@3 read $i certain value (written place)',
				'@4 writeThrough $rows certain list',
			],
			self::effects('Constructs', 'destructuring'),
		);
	}

	public function testAForeachWritesOrBindsItsVariablesPerIteration(): void
	{
		self::assertSame(
			[
				'@0 write $x certain parameter',
				'@1 read $x certain value',
				'@2 write $k certain foreach:key',
				'@2 write $v certain foreach:value',
				'@3 read $x certain value',
				'@4 bind $r certain foreach:value',
				'@5 read $x certain value',
				'@6 write $p certain list',
				'@6 write $q certain list',
			],
			self::effects('Constructs', 'foreachVariables'),
		);
	}

	public function testACatchWritesItsVariable(): void
	{
		self::assertSame(
			['@1 read $this certain value', '@2 write $e certain catch'],
			self::effects('Constructs', 'caught'),
		);
	}

	public function testStaticAndGlobalExposeTheVariable(): void
	{
		self::assertSame(
			['@1 exposed $s certain static', '@2 exposed $g certain global'],
			self::effects('Constructs', 'staticAndGlobal'),
		);
	}

	public function testAReferenceBindsBothSides(): void
	{
		self::assertSame(
			[
				'@0 write $b certain parameter',
				'@0 write $d certain parameter',
				'@1 bind $b certain referenced:assign',
				'@1 bind $a certain reference',
				'@2 bind $d certain referenced:arrayItem',
				'@3 write $c certain assign',
			],
			self::effects('Constructs', 'reference'),
		);
	}

	public function testAnIncrementOrDecrementUpdates(): void
	{
		self::assertSame(
			[
				'@0 write $c certain parameter',
				'@1 update $a certain increment:++',
				'@2 update $b certain increment:--',
				'@3 writeThrough $c certain increment:++',
			],
			self::effects('Constructs', 'increment'),
		);
	}

	public function testUnsetOfALocalUnsetsIt(): void
	{
		self::assertSame(
			['@0 write $a certain parameter', '@1 unset $a certain unset'],
			self::effects('Constructs', 'unsetVariable'),
		);
	}

	public function testUnsetOfAnOffsetOrPropertyWritesThrough(): void
	{
		self::assertSame(
			[
				'@0 write $a certain parameter',
				'@0 write $o certain parameter',
				'@1 writeThrough $a certain unset',
				'@1 writeThrough $o certain unset',
			],
			self::effects('Constructs', 'unsetPlace'),
		);
	}

	public function testAnArgumentMayBePassedByReference(): void
	{
		self::assertSame(
			[
				'@0 write $a certain parameter',
				'@0 write $b certain parameter',
				'@0 write $c certain parameter',
				'@0 write $d certain parameter',
				'@0 write $e certain parameter',
				'@1 read $a possible byReference:function',
				'@2 mayWrite $a possible byReference:function',
				'@3 read $this certain value',
				'@4 read $b possible byReference:method',
				'@5 mayWrite $b possible byReference:method',
				'@6 read $c possible byReference:static',
				'@7 mayWrite $c possible byReference:static',
				'@8 read $d possible byReference:new',
				'@9 mayWrite $d possible byReference:new',
				'@10 read $e certain value',
				'@11 writeThrough $e possible byReference:function',
			],
			self::effects('Constructs', 'byReferenceArgument'),
		);
	}

	public function testAClosureUseExposesTheVariableAndBindsItAtTheClosuresEntry(): void
	{
		self::assertSame(
			['@0 write $x certain parameter', '@1 exposed $x certain closureUse:byValue'],
			self::effects('Constructs', 'closureUse'),
		);
		self::assertSame(
			['@0 write $x certain closureUse:byValue', '@1 read $x certain value'],
			self::effects('Constructs', 'closureUse', Closure::class),
		);
	}

	public function testAClosureUseByReferenceExposesTheVariableAndBindsItAtTheClosuresEntry(): void
	{
		self::assertSame(
			['@0 write $x certain parameter', '@1 exposed $x certain closureUse:byReference'],
			self::effects('Constructs', 'closureUseByReference'),
		);
		self::assertSame(
			['@0 bind $x certain closureUse:byReference', '@1 write $x certain assign'],
			self::effects('Constructs', 'closureUseByReference', Closure::class),
		);
	}

	public function testAnArrowFunctionCapturesByValueWhatItsBodyNames(): void
	{
		self::assertSame(
			['@0 write $x certain parameter', '@1 exposed $x certain arrowFunction:byValue'],
			self::effects('Constructs', 'arrowFunction'),
		);
		self::assertSame(
			[
				'@0 write $p certain parameter',
				'@0 write $x certain arrowFunction:byValue',
				'@1 read $x certain value',
				'@2 read $p certain value',
				'@3 read $this certain value',
			],
			self::effects('Constructs', 'arrowFunction', ArrowFunction::class),
		);
	}

	public function testFunctionsAndVariableVariablesReachTheScopeByName(): void
	{
		self::assertSame(
			[
				'@0 write $a certain parameter',
				'@0 write $n certain parameter',
				'@0 write $s certain parameter',
				'@1 read $a possible byReference:function',
				'@2 mayWrite $a possible byReference:function',
				'@2 mayWrite * possible scopeByName:extract',
				'@3 read $n certain value (written place)',
				'@4 write $$ certain assign',
				'@5 mayWrite * possible eval',
				'@6 read * never scopeByName:compact',
				'@6 read $a certain scopeByName:compact',
				'@7 read * certain scopeByName:get_defined_vars',
				'@8 read $s possible byReference:function',
				'@9 mayWrite $s possible byReference:function',
				'@9 mayWrite * possible scopeByName:parse_str',
				'@10 read $s possible byReference:function',
				'@11 read $out possible byReference:function',
				'@12 mayWrite $s possible byReference:function',
				'@12 mayWrite $out possible byReference:function',
				'@12 mayWrite * never scopeByName:parse_str',
			],
			self::effects('Constructs', 'scopeByName'),
		);
	}

	public function testAnIncludeMayWriteEveryVariable(): void
	{
		self::assertSame(['@1 mayWrite * possible include:include'], self::effects('Constructs', 'included'));
	}

	public function testIssetEmptyAndCoalesceReadGuarded(): void
	{
		self::assertSame(
			[
				'@0 write $e certain parameter',
				'@1 guardedRead $a certain isset',
				'@2 guardedRead $b certain isset',
				'@3 guardedRead $c certain empty',
				'@4 guardedRead $d certain coalesce',
				'@5 read $e certain value',
			],
			self::effects('Constructs', 'guarded'),
		);
	}

	public function testParametersAreWrittenOrBoundAtTheEntry(): void
	{
		self::assertSame(
			['@0 write $a certain parameter', '@0 bind $b certain parameter:&', '@0 write $c certain parameter:...'],
			self::effects('Constructs', 'parameters'),
		);
	}

	/**
	 * @requires PHP >= 8.0
	 */
	public function testPhp8Constructs(): void
	{
		self::assertSame(['@0 write $a certain parameter'], self::effects('Constructs80', '__construct'));
		self::assertSame(
			[
				'@0 write $a certain parameter',
				'@0 write $b certain parameter',
				'@0 write $c certain parameter',
				'@1 read $a certain value',
				'@2 read $b certain value',
				'@3 read $c certain value',
			],
			self::effects('Constructs80', 'matched'),
		);
		self::assertSame(
			[
				'@0 write $a certain parameter',
				'@0 write $c certain parameter',
				'@0 write $d certain parameter',
				'@1 read $a certain value',
				'@2 read $c certain value',
				'@3 read $d possible byReference:nullsafeMethod',
				'@4 mayWrite $d possible byReference:nullsafeMethod',
			],
			self::effects('Constructs80', 'nullsafe'),
		);
		self::assertSame(
			['@0 write $y certain parameter', '@1 guardedRead $y certain coalesce', '@2 write $x certain assign'],
			self::effects('Constructs80', 'thrown'),
		);
		self::assertSame(
			['@0 write $o certain parameter', '@1 mayWrite * never scopeByName:extract', '@2 read $o certain value'],
			self::effects('Constructs80', 'firstClassCallables'),
		);
		self::assertSame(
			['@1 write $x certain assign', '@2 read $x certain value'],
			self::effects('Constructs80', 'label'),
		);
	}

	/**
	 * @requires PHP >= 8.0
	 */
	public function testPhp85Constructs(): void
	{
		self::assertSame(
			[
				'@0 write $a certain parameter',
				'@0 write $v certain parameter',
				'@1 read $a certain cloneWith',
				'@2 read $v certain value',
				'@3 mayWrite $a never byReference:function',
				'@4 write $b certain assign',
			],
			self::effects('Constructs85', 'cloneWith'),
		);
		self::assertSame(
			['@0 write $a certain parameter', '@1 read $a certain value'],
			self::effects('Constructs85', 'piped'),
		);
	}

	public function testTheEffectsAreComputedOncePerBodyNodeAndKeptOnIt(): void
	{
		$method = self::body('Constructs', 'assign');
		$before = VariableEffects::computed();
		$effects = VariableEffects::of($method);
		self::assertSame($effects, VariableEffects::of($method));
		self::assertSame($before + 1, VariableEffects::computed());

		$reparsed = self::body('Constructs', 'assign');
		self::assertNotSame($effects, VariableEffects::of($reparsed));
		self::assertSame($before + 2, VariableEffects::computed());

		$copy = clone $method;
		self::assertSame($effects, VariableEffects::of($copy), 'a shallow clone shares the statements: one body');
		self::assertSame($before + 2, VariableEffects::computed());
	}

	public function testPointsEffectsAtAPointAndOfStatements(): void
	{
		$method = self::body('Constructs', 'foreachVariables');
		$effects = VariableEffects::of($method);
		self::assertCount(7, $effects->points());
		$foreach = $method->stmts[0] ?? null;
		self::assertInstanceOf(Foreach_::class, $foreach);
		$point = $effects->pointOf($foreach);
		self::assertNotNull($point);
		self::assertSame(2, $point->getId());
		self::assertSame(
			['write $k', 'write $v'],
			array_map(
				static fn (VariableEffect $effect): string => $effect->getKind() . ' $' . $effect->getName(),
				$effects->effectsAt($point),
			),
		);
		self::assertCount(8, $effects->effectsIn($method->stmts ?? []));
		self::assertCount(2, $effects->effectsIn([$method->stmts[1] ?? $foreach]));
		self::assertCount(4, $effects->effectsOn('x'));
		self::assertSame([], $effects->effectsIn([]));
	}

	public function testClosuresAreBodiesOfTheirOwn(): void
	{
		$effects = VariableEffects::of(self::body('Constructs', 'closureUse'));
		self::assertCount(1, $effects->closures());
		self::assertInstanceOf(Closure::class, $effects->closures()[0]->getNode());
	}

	public function testTiersJoin(): void
	{
		self::assertSame(Tier::CERTAIN, Tier::join(Tier::CERTAIN, Tier::CERTAIN));
		self::assertSame(Tier::NEVER, Tier::join(Tier::NEVER, Tier::NEVER));
		self::assertSame(Tier::POSSIBLE, Tier::join(Tier::CERTAIN, Tier::NEVER));
		self::assertSame(Tier::POSSIBLE, Tier::join(Tier::POSSIBLE, Tier::CERTAIN));
	}

	/**
	 * @param class-string<Node> $inner
	 * @return list<string>
	 */
	private static function effects(string $fixture, string $method, ?string $inner = null): array
	{
		$node = self::body($fixture, $method);
		if ($inner !== null) {
			$node = (new NodeFinder())->findFirstInstanceOf($node->stmts ?? [], $inner);
			self::assertTrue($node instanceof Closure || $node instanceof ArrowFunction);
		}

		return array_map(
			static fn (VariableEffect $effect): string => sprintf(
				'@%d %s %s %s %s%s%s',
				$effect->getPoint()->getId(),
				$effect->getKind(),
				$effect->getName() !== null ? '$' . $effect->getName() : ($effect->isVariableVariable() ? '$$' : '*'),
				self::tier($effect->getTier()),
				$effect->getReason()->getKind(),
				$effect->getReason()->getDetail() === '' ? '' : ':' . $effect->getReason()->getDetail(),
				$effect->isInWrittenPlace() ? ' (written place)' : '',
			),
			VariableEffects::of($node)->effects(),
		);
	}

	private static function tier(int $tier): string
	{
		return $tier === Tier::CERTAIN ? 'certain' : ($tier === Tier::POSSIBLE ? 'possible' : 'never');
	}

	private static function body(string $fixture, string $method): ClassMethod
	{
		$code = file_get_contents(__DIR__ . '/../Fixtures/Facts/' . $fixture . '.php');
		self::assertNotFalse($code);
		$stmts = (new ParserFactory())->createForVersion(PhpVersion::fromComponents(8, 5))->parse($code);
		self::assertNotNull($stmts);
		$node = (new NodeFinder())->findFirst(
			$stmts,
			static fn (Node $node): bool => $node instanceof ClassMethod && $node->name->toString() === $method,
		);
		self::assertInstanceOf(ClassMethod::class, $node);

		return $node;
	}

}
