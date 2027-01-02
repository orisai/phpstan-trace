<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\CallEffect;
use OriPhpstan\Trace\Facts\ObjectFacts;
use OriPhpstan\Trace\Facts\ObjectFlow;
use OriPhpstan\Trace\Facts\Place;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Facts\VariableEffectsBuilder;
use PhpParser\Node;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;

/**
 * The identity facts per construct: which objects a place holds at a marker (`atN()`, pure like every constructor by
 * the fixtures' domain), aliases, the events, cloning in each of its ways.
 */
final class ObjectFactsTest extends TestCase
{

	use ParsesBodies;
	use DescribesObjects;

	public function testAllocationsAliasesAndRewrites(): void
	{
		[$body, $objects] = self::objects('<?php function f($p) {
			$a = new A();
			$b = $a;
			at1();
			$b = new B();
			$c = $p;
			at2();
		}');
		$at1 = self::marker($body, 'at1');
		$at2 = self::marker($body, 'at2');

		self::assertSame('new@2', self::held($objects->identitiesAt('a', $at1)));
		self::assertTrue($objects->mustAlias('a', 'b', $at1));
		self::assertSame('new@5', self::held($objects->identitiesAt('b', $at2)));
		self::assertFalse($objects->mayAlias('a', 'b', $at2));
		self::assertSame('parameter:p', self::held($objects->identitiesAt('c', $at2)));
		self::assertTrue($objects->mustAlias('c', 'p', $at2));
		self::assertFalse($objects->mayAlias('a', 'p', $at2), 'a new object not escaped is no parameter');
		self::assertSame('other', self::held($objects->identitiesAt('d', $at2)), 'undefined');
	}

	public function testBranchesJoinToSetsAndLoopsToSummaries(): void
	{
		[$body, $objects] = self::objects('<?php function f($c, $xs) {
			if ($c) {
				$a = new A();
			} else {
				$a = new B();
			}
			at1();
			foreach ($xs as $x) {
				$o = new O();
				if ($x) {
					$keep = $o;
				}
				at2();
			}
			at3();
		}');

		self::assertSame('new@3? new@5?', self::held($objects->identitiesAt('a', self::marker($body, 'at1'))));
		self::assertSame('new@9', self::held($objects->identitiesAt('o', self::marker($body, 'at2'))));
		self::assertSame(
			'new@9*? new@9? other',
			self::held($objects->identitiesAt('keep', self::marker($body, 'at2'))),
		);
		self::assertFalse(
			$objects->mustAlias('o', 'keep', self::marker($body, 'at2')),
			'keep may be an earlier iteration\'s',
		);
		self::assertTrue($objects->mayAlias('o', 'keep', self::marker($body, 'at2')));
		self::assertSame('new@9? other', self::held($objects->identitiesAt('o', self::marker($body, 'at3'))));
	}

	public function testFieldsStrongAndWeakUpdatesAndThis(): void
	{
		[$body, $objects] = self::objects('<?php function f($form, $other, $c) {
			$this->form = $form;
			at1();
			$o = new A();
			$o->f = $form;
			$o->f = $other;
			at2();
			if ($c) {
				$p = $o;
			} else {
				$p = new B();
			}
			$p->f = $form;
			at3();
			$this->run();
			at4();
		}');

		self::assertSame(
			'parameter:form',
			self::held($objects->identitiesAt(self::place('$this->form'), self::marker($body, 'at1'))),
		);
		self::assertSame(
			'parameter:other',
			self::held($objects->identitiesAt(self::place('$o->f'), self::marker($body, 'at2'))),
		);
		self::assertSame(
			'parameter:form? parameter:other?',
			self::held($objects->identitiesAt(self::place('$o->f'), self::marker($body, 'at3'))),
			'$p may be $o: a weak update',
		);
		self::assertSame(
			'parameter:form? other',
			self::held($objects->identitiesAt(self::place('$this->form'), self::marker($body, 'at4'))),
			'an unknown method of $this may rebind its field',
		);
		self::assertSame(
			'parameter:form? parameter:other?',
			self::held($objects->identitiesAt(self::place('$o->f'), self::marker($body, 'at4'))),
			'$o did not escape: the unknown call cannot reach it',
		);
	}

	public function testModificationEvents(): void
	{
		[$body, $objects] = self::objects('<?php function f($form, $c) {
			$o = new A();
			$o->p = 1;
			$o["k"] = 1;
			$o->run();
			$o->name();
			at1();
			if ($c) {
				$o->p = 2;
			}
			$form->addText("a");
			$this->keep($o);
			at2();
		}', ['name' => CallEffect::pure()]);
		$o = $objects->identitiesAt('o', self::marker($body, 'at1'))->single();
		self::assertNotNull($o);

		self::assertSame(
			'argument new@2@12 possible, call new@2@5 possible, call new@2@6 never, escape new@2@4 never,'
			. ' unknownCode new@2@11 possible, unknownCode new@2@12 possible, unknownCode new@2@4 possible,'
			. ' unknownCode new@2@5 possible, write new@2@3 certain, write new@2@4 possible, write new@2@9 certain',
			self::events($objects->eventsOf($o)),
		);
	}

	public function testExplicitCloneIsANewObjectWithTheChildrenShared(): void
	{
		$code = '<?php function f($child, $other) {
			$a = new A();
			$a->c = $child;
			$b = clone $a;
			at1();
			$b->c = $other;
			at2();
		}';
		[$body, $objects] = self::objects($code);
		$at1 = self::marker($body, 'at1');
		$at2 = self::marker($body, 'at2');

		self::assertSame('clone@4', self::held($objects->identitiesAt('b', $at1)));
		self::assertFalse($objects->mayAlias('a', 'b', $at1));
		self::assertSame(
			'parameter:child? other',
			self::held($objects->identitiesAt(self::place('$b->c'), $at1)),
			'__clone() not known',
		);
		self::assertSame('parameter:other', self::held($objects->identitiesAt(self::place('$b->c'), $at2)));
		self::assertSame(
			'parameter:child',
			self::held($objects->identitiesAt(self::place('$a->c'), $at2)),
			'the original keeps its own',
		);
		$b = $objects->identitiesAt('b', $at1)->single();
		self::assertNotNull($b);
		self::assertSame(['new#0'], $b->getSources());

		$shallow = static fn (Assumptions $assumptions, Node $body): Assumptions => $assumptions->withCall(
			self::first($body, Clone_::class),
			CallEffect::cloned([]),
		);
		[$body, $objects] = self::objects($code, [], $shallow);
		self::assertSame(
			'parameter:child',
			self::held($objects->identitiesAt(self::place('$b->c'), self::marker($body, 'at1'))),
			'no __clone(): the copy holds the same child',
		);
		self::assertTrue($objects->mustAlias(self::place('$a->c'), self::place('$b->c'), self::marker($body, 'at1')));

		$deep = static fn (Assumptions $assumptions, Node $body): Assumptions => $assumptions->withCall(
			self::first($body, Clone_::class),
			CallEffect::cloned(['c']),
		);
		[$body, $objects] = self::objects($code, [], $deep);
		self::assertSame(
			'freshResult:c@4',
			self::held($objects->identitiesAt(self::place('$b->c'), self::marker($body, 'at1'))),
			'a deep-cloning __clone(): the copy\'s own child',
		);
	}

	public function testCloneWithReplacesNamedPropertiesOnTheCopy(): void
	{
		[$body, $objects] = self::objects('<?php function f($child, $other) {
			$a = new A();
			$a->c = $child;
			$b = clone($a, ["c" => $other]);
			at1();
		}', [], static fn (Assumptions $assumptions, Node $body): Assumptions => $assumptions->withCall(
			self::first($body, Node\Expr\FuncCall::class),
			CallEffect::cloned([]),
		));
		$at1 = self::marker($body, 'at1');

		self::assertSame('clone@4', self::held($objects->identitiesAt('b', $at1)));
		self::assertSame('parameter:other', self::held($objects->identitiesAt(self::place('$b->c'), $at1)));
		self::assertSame('parameter:child', self::held($objects->identitiesAt(self::place('$a->c'), $at1)));
	}

	public function testWithersMutableTwinsAndDiscardedCopies(): void
	{
		$methods = [
			'withHost' => CallEffect::pure()->returning(CallEffect::RETURNS_COPY)->because('wither'),
			'withPort' => CallEffect::pure()->returning(CallEffect::RETURNS_COPY)->because('wither'),
			'setHost' => CallEffect::pure()->withReceiver(Tier::CERTAIN)->returning(CallEffect::RETURNS_RECEIVER),
		];
		[$body, $objects] = self::objects('<?php function f() {
			$a = new UrlImmutable();
			$b = $a->withHost("x");
			$a->withPort(1);
			$m = new Url();
			$n = $m->setHost("x");
			at1();
		}', $methods);
		$at1 = self::marker($body, 'at1');

		self::assertSame('copy@3', self::held($objects->identitiesAt('b', $at1)));
		self::assertFalse($objects->mayAlias('a', 'b', $at1));
		$a = $objects->identitiesAt('a', $at1)->single();
		self::assertNotNull($a);
		self::assertSame(
			'call new@2@3 never, call new@2@4 never, cloned new@2@3 never, cloned new@2@4 never',
			self::events($objects->eventsOf($a)),
		);
		self::assertTrue($objects->mustAlias('m', 'n', $at1));
		$m = $objects->identitiesAt('m', $at1)->single();
		self::assertNotNull($m);
		self::assertSame('call new@5@6 certain', self::events($objects->eventsOf($m)));
		self::assertSame(
			'discardedCopy copy@4@4 never',
			self::events($objects->discardedCopies()),
			'the result of withPort() is lost; the receiver unchanged',
		);
		self::assertSame('copy', $objects->discardedCopies()[0]->getReason()->getDetail());
	}

	public function testClosureCapturesByValueAndByReference(): void
	{
		[$body, $objects] = self::objects('<?php function f($p) {
			$o = new A();
			$v = function () use ($o) { $o->x = 1; };
			$r = function () use (&$o) { $o = null; };
			at1();
			$v();
			at2();
			$r();
			at3();
			$o = new B();
			$p->handlers[] = $r;
			at4();
			$p->fire();
			at5();
		}');
		$o2 = $objects->identitiesAt('o', self::marker($body, 'at1'))->single();
		self::assertNotNull($o2);

		self::assertSame(
			'new@2',
			self::held($objects->identitiesAt('o', self::marker($body, 'at2'))),
			'by value: the closure modifies the object, not the variable',
		);
		self::assertSame(
			'run new@2@6 possible',
			self::events($objects->modificationsOf($o2, self::marker($body, 'at1'), self::marker($body, 'at2'))),
		);
		self::assertSame(
			'new@2? opaque:o@8?',
			self::held($objects->identitiesAt('o', self::marker($body, 'at3'))),
			'running the closure may rebind $o',
		);
		self::assertSame(
			'new@10',
			self::held($objects->identitiesAt('o', self::marker($body, 'at4'))),
			'the closure only escapes now',
		);
		self::assertSame(
			'new@10? opaque:o@13?',
			self::held($objects->identitiesAt('o', self::marker($body, 'at5'))),
			'an unknown call after the reference escaped',
		);
	}

	public function testACreatedCallableHoldsItsReceiverAndTheArgumentsItFixes(): void
	{
		[$body, $objects] = self::objects('<?php function f($p) {
			$o = new A();
			$q = new B(); at0();
			$c = $o->add($q, ?);
			$d = $o->run(...);
			at1();
			$c(1);
			at2();
			$d();
			at3();
			$e = clone(?);
			$g = $c(...);
			$s = self::make($q, ?);
			at4();
			$p->handlers[] = $s;
			at5();
			$p->fire();
			at6();
		}');
		$at = static fn (string $marker): Node => self::marker($body, $marker);
		$o = $objects->identitiesAt('o', $at('at0'))->single();
		$q = $objects->identitiesAt('q', $at('at0'))->single();
		self::assertNotNull($o);
		self::assertNotNull($q);

		self::assertSame('', self::events($objects->modificationsOf($o, $body, $at('at1'))), 'creating calls nothing');
		self::assertSame('', self::events($objects->modificationsOf($q, $body, $at('at1'))));
		self::assertSame(
			'run new@2@7 possible',
			self::events($objects->modificationsOf($o, $at('at1'), $at('at2'))),
		);
		self::assertSame(
			'run new@3@7 possible',
			self::events($objects->modificationsOf($q, $at('at1'), $at('at2'))),
		);
		self::assertSame(
			'run new@2@9 possible',
			self::events($objects->modificationsOf($o, $at('at2'), $at('at3'))),
		);
		self::assertSame('', self::events($objects->modificationsOf($q, $at('at2'), $at('at3'))));
		self::assertSame('', self::events($objects->modificationsOf($q, $at('at3'), $at('at4'))));
		self::assertSame(
			'unknownCode new@3@17 possible',
			self::events($objects->modificationsOf($q, $at('at5'), $at('at6'))),
			'the callable kept elsewhere may run',
		);
	}

	public function testArraysShareTheirObjects(): void
	{
		[$body, $objects] = self::objects('<?php function f($q, $xs) {
			$o = new A();
			$arr = ["k" => $o, $q];
			$copy = $arr;
			$x = $copy["k"];
			$y = $arr[0];
			[$l, $m] = [$q, $o];
			$spread = [...$arr];
			$s = $spread[1];
			$arr["k"] = new B();
			at1();
		}');
		$at1 = self::marker($body, 'at1');

		self::assertTrue($objects->mustAlias('x', 'o', $at1), 'the array copy holds the same object');
		self::assertSame('parameter:q', self::held($objects->identitiesAt('y', $at1)));
		self::assertTrue($objects->mustAlias('m', 'o', $at1));
		self::assertSame(
			'new@2? parameter:q? other',
			self::held($objects->identitiesAt('s', $at1)),
			'spread: some element',
		);
		self::assertSame(
			'new@2',
			self::held($objects->identitiesAt(self::place('$copy["k"]'), $at1)),
			'the copy keeps its element',
		);
		self::assertSame('new@10', self::held($objects->identitiesAt(self::place('$arr["k"]'), $at1)));
	}

	public function testReferencesGlobalsAndStatics(): void
	{
		[$body, $objects] = self::objects('<?php function f($y) {
			$b = new A();
			$a = &$b;
			$b = $y;
			at1();
			global $g;
			static $s;
			at2();
			$y->run();
			at3();
		}');

		self::assertSame(
			'parameter:y',
			self::held($objects->identitiesAt('a', self::marker($body, 'at1'))),
			'a write of either is a write of both',
		);
		self::assertSame('opaque:g@6', self::held($objects->identitiesAt('g', self::marker($body, 'at2'))));
		self::assertSame(
			'opaque:g@6? opaque:g@9?',
			self::held($objects->identitiesAt('g', self::marker($body, 'at3'))),
			'an unknown call may rebind a global',
		);
	}

	public function testModifiedBetweenAndEscapes(): void
	{
		$methods = [
			'addText' => CallEffect::pure()->withReceiver(Tier::CERTAIN)->because('domain:add'),
			'getName' => CallEffect::pure(),
		];
		[$body, $objects] = self::objects('<?php function f($c) {
			$form = new Form();
			$form->addText("a");
			at1();
			if ($c) {
				$form->getName();
			}
			at2();
			$form->p = 1;
			at3();
			$this->form = $form;
			at4();
			$form = new Form();
			at5();
		}', $methods);

		$unmodified = $objects->modifiedBetween('form', self::marker($body, 'at1'), self::marker($body, 'at2'));
		self::assertSame(Tier::CERTAIN, $unmodified->getSame());
		self::assertSame(Tier::NEVER, $unmodified->getModified(), 'a pure method');
		$written = $objects->modifiedBetween('form', self::marker($body, 'at1'), self::marker($body, 'at3'));
		self::assertSame(Tier::CERTAIN, $written->getModified());
		self::assertSame('write new@2@9 certain', self::events($written->getEvents()));
		$rebound = $objects->modifiedBetween('form', self::marker($body, 'at4'), self::marker($body, 'at5'));
		self::assertSame(Tier::NEVER, $rebound->getSame(), 'another object');

		$form = $objects->identitiesAt('form', self::marker($body, 'at1'))->single();
		self::assertNotNull($form);
		self::assertSame(Tier::NEVER, $objects->escapes($form, self::marker($body, 'at3')));
		self::assertSame(Tier::CERTAIN, $objects->escapes($form, self::marker($body, 'at4')));
	}

	public function testABodyWithGotoKnowsNothingOfWhatAPlaceHolds(): void
	{
		[$body, $objects] = self::objects('<?php function f() {
			$a = new A();
			goto next;
			next:
			at1();
		}');
		$at1 = self::marker($body, 'at1');

		self::assertTrue($objects->isOpen());
		$held = $objects->identitiesAt('a', $at1);
		self::assertTrue($held->mayHoldOther(), 'an open body may hold anything');
		self::assertNull($held->single());
		self::assertTrue($objects->mayAlias('a', 'b', $at1));
		self::assertFalse($objects->mustAlias('a', 'a', $at1));
		self::assertTrue($objects->modifiedBetween('a', $at1, $at1)->getFrom()->mayHoldOther());
	}

	public function testAPointNoPathReachesHoldsNothing(): void
	{
		[$body, $objects] = self::objects('<?php function f() {
			$a = new A();
			return;
			at1();
		}');

		self::assertFalse($objects->isOpen());
		self::assertSame('', self::held($objects->identitiesAt('a', self::marker($body, 'at1'))));
	}

	public function testOneBuildAnswersEveryQueryWithoutVisitingSyntax(): void
	{
		$body = self::bodyOf('<?php function f($p, $xs) {
			$a = new A();
			foreach ($xs as $x) {
				$b = clone $a;
				$b->c = $x;
				$a = $b->withX($p);
			}
			at1();
		}');
		$facts = VariableEffects::of($body);
		$objects = $facts->objects();
		$visits = ObjectFlow::visits();
		$syntax = VariableEffectsBuilder::visits();
		self::assertSame($objects, $facts->objects());
		$at = self::marker($body, 'at1');
		$queries = 0;
		$first = $body->stmts[0] ?? null;
		self::assertNotNull($first);
		foreach (['a', 'b', 'p', 'x', 'xs'] as $mine) {
			foreach (['a', 'b', 'p', 'x', 'xs'] as $theirs) {
				$objects->mayAlias($mine, $theirs, $at);
				$objects->mustAlias($mine, $theirs, $at);
				$objects->modifiedBetween($mine, $first, $at);
				$queries += 3;
			}

			$objects->identitiesAt($mine, $at);
			$queries++;
		}

		foreach ($objects->objects() as $object) {
			$objects->escapes($object, $at);
			$objects->eventsOf($object);
			$queries += 2;
		}

		self::assertGreaterThan(100, $queries);
		self::assertSame($visits, ObjectFlow::visits());
		self::assertSame($syntax, VariableEffectsBuilder::visits());
	}

	/**
	 * @template T of Node
	 * @param class-string<T> $class
	 * @return T
	 */
	private static function first(Node $body, string $class): Node
	{
		$found = (new NodeFinder())->findFirstInstanceOf($body, $class);
		self::assertNotNull($found);

		return $found;
	}

	/**
	 * @param array<string, CallEffect> $methods
	 * @param (callable(Assumptions, Node): Assumptions)|null $assume
	 * @return array{Node\Stmt\Function_|Node\Stmt\ClassMethod, ObjectFacts}
	 */
	private static function objects(string $code, array $methods = [], ?callable $assume = null): array
	{
		$body = self::bodyOf($code);
		$facts = VariableEffects::of($body);
		$assumptions = Assumptions::none()->withCallEffects($facts, new MarkerCallEffects($methods));
		if ($assume !== null) {
			$assumptions = $assume($assumptions, $body);
		}

		return [$body, $facts->objects($assumptions)];
	}

	private static function place(string $code): Place
	{
		$parser = (new ParserFactory())->createForVersion(PhpVersion::fromComponents(8, 5));
		$stmts = $parser->parse('<?php ' . $code . ';');
		$statement = $stmts[0] ?? null;
		self::assertInstanceOf(Expression::class, $statement);

		return Place::of($statement->expr);
	}

}
