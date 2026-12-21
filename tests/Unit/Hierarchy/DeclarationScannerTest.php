<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy;

use OriPhpstan\Trace\Hierarchy\DeclarationScanner;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function array_column;
use function array_keys;
use function token_get_all;

/**
 * @phpstan-import-type Facts from DeclarationScanner
 */
final class DeclarationScannerTest extends BaseTestCase
{

	public function testClassLikesWithTheirParentsInterfacesTraitsAndMethods(): void
	{
		$facts = self::scan(<<<'PHP'
<?php
namespace App\Ui;

use App\Base\Control as BaseControl;
use App\{Mailer, Contracts\Sender as S};
use function strlen;

abstract class A extends BaseControl implements S, \Countable
{
	use \App\Traits\T1, T2 { T2::foo as protected bar; baz as qux; m as private; T1::n as final; }
	public function __construct() { parent::__construct(); $f = function () use ($x) { return 1; }; }
	final protected static function helper(): void
	{
		$o = new class(1, new class extends Mailer {}) extends A { public function x() {} };
	}
	abstract public function count(): int;
	private function &ref() { return $this->x; }
	public function list() {}
}
if (true) { class Cond extends A { public function __construct() {} } }
interface I extends S, \Countable {}
final class F extends namespace\A {}
echo A::class;
PHP);

		self::assertCount(6, $facts['classes']);
		[$a, $anonymous, $innerAnonymous, $cond, $interface, $final] = $facts['classes'];

		self::assertSame('App\Ui\A', $a['name']);
		self::assertSame('App\Base\Control', $a['parent']);
		self::assertSame(['App\Contracts\Sender', 'Countable'], $a['supertypes']);
		self::assertSame(['App\Traits\T1', 'App\Ui\T2'], $a['traits']);
		self::assertSame(
			[['foo', 'bar', 'protected', false], ['baz', 'qux', null, false], ['m', null, 'private', false], ['n', null, null, true]],
			$a['adaptations'],
		);
		self::assertSame(['__construct', 'helper', 'count', 'ref', 'list'], array_keys($a['methods']));
		self::assertSame(['helper', 'protected', true, false, true], $a['methods']['helper']);
		self::assertSame(['count', 'public', false, true, false], $a['methods']['count']);
		self::assertSame(['ref', 'private', false, false, false], $a['methods']['ref']);
		self::assertTrue($a['abstract']);
		self::assertFalse($a['final']);
		self::assertFalse($a['conditional']);
		self::assertTrue($a['constructor']);

		self::assertNull($anonymous['name']);
		self::assertSame('App\Ui\A', $anonymous['parent']);
		self::assertSame(['x'], array_keys($anonymous['methods']));
		self::assertSame('App\Mailer', $innerAnonymous['parent']);
		self::assertSame([], $innerAnonymous['methods']);

		self::assertSame('App\Ui\Cond', $cond['name']);
		self::assertTrue($cond['conditional']);
		self::assertFalse($cond['constructor']);

		self::assertSame(DeclarationScanner::INTERFACE_, $interface['kind']);
		self::assertNull($interface['parent']);
		self::assertSame(['App\Contracts\Sender', 'Countable'], $interface['supertypes']);

		self::assertTrue($final['final']);
		self::assertSame('App\Ui\A', $final['parent']);
	}

	public function testConstantsWithTheirVisibilityAndFinal(): void
	{
		$facts = self::scan(<<<'PHP'
<?php
const TOP = 1;
class A
{
	const PLAIN = [1, 2], SECOND = self::PLAIN;
	final protected const string TYPED = 'x';
	private const LIST = ['k' => 1];
	public function m() { $f = fn () => 1; }
}
trait T { public const FROM_TRAIT = 1; }
interface I { const IN_INTERFACE = 1; }
PHP);

		[$a, $trait, $interface] = $facts['classes'];
		self::assertSame(
			[
				'PLAIN' => ['public', false],
				'SECOND' => ['public', false],
				'TYPED' => ['protected', true],
				'LIST' => ['private', false],
			],
			$a['constants'],
		);
		self::assertSame(['FROM_TRAIT' => ['public', false]], $trait['constants']);
		self::assertSame(['IN_INTERFACE' => ['public', false]], $interface['constants']);
	}

	public function testThePropertiesABodyMayWrite(): void
	{
		$facts = self::scan(<<<'PHP'
<?php
class A {
	public function m($o) {
		$this->assigned = 1;
		$this->appended[] = 1;
		$this->keyed['k']['j'] .= 'x';
		$this->counter++;
		--$this->down;
		$r = &$this->referenced;
		foo($this->argument, 1);
		unset($this->unset);
		[$this->first, [$this->nested]] = $x;
		list($this->listed) = $x;
		foreach ($x as $this->target) {}
		foreach ($x as [$this->inForeach]) {}
		$o->other = 1;
		self::$static = 1;
		$this->$dynamic = 1;
		$this->object->deep = 1;
		if ($this->read) {}
		isset($this->checked);
		$y = $this->alsoRead;
		$this->call($this->read2 ?? null);
		$z = [$this->literal];
		$this->method();
		$this->chain->method($a);
		$q = fn () => $this->arrow ??= 1;
	}
}
PHP);

		self::assertSame(
			[
				'*',
				'appended',
				'argument',
				'arrow',
				'assigned',
				'counter',
				'deep',
				'down',
				'first',
				'inForeach',
				'keyed',
				'listed',
				'nested',
				'other',
				'referenced',
				'static',
				'target',
				'unset',
			],
			$facts['classes'][0]['writes'],
		);
		self::assertSame(
			[
				'*',
				'alsoRead',
				'appended',
				'argument',
				'arrow',
				'assigned',
				'chain',
				'checked',
				'counter',
				'deep',
				'down',
				'first',
				'inForeach',
				'keyed',
				'listed',
				'literal',
				'nested',
				'object',
				'other',
				'read',
				'read2',
				'referenced',
				'static',
				'target',
				'unset',
			],
			$facts['classes'][0]['accesses'],
		);
	}

	public function testThePropertiesABodyAccessesAreNoMethodCalls(): void
	{
		$facts = self::scan(<<<'PHP'
<?php
class A {
	public function m() {
		$this->form->addText('x');
		$this?->nullsafe->getName();
		$this->method();
		$this->{$name}();
		self::staticCall();
		static::$held['k'] = 1;
		$this->items[0]();
		return $this->kept;
	}
}
PHP);

		self::assertSame(['form', 'held', 'items', 'kept', 'nullsafe'], $facts['classes'][0]['accesses']);
		self::assertSame(['held'], $facts['classes'][0]['writes']);
	}

	public function testBracedNamespacesAndGlobalCode(): void
	{
		$facts = self::scan(<<<'PHP'
<?php
namespace One {
	use Two\B;
	class A extends B {}
}
namespace {
	class G extends One\A {}
	function f() { class Inside extends G {} }
}
PHP);

		self::assertSame('Two\B', $facts['classes'][0]['parent']);
		self::assertFalse($facts['classes'][0]['conditional']);
		self::assertSame('One\A', $facts['classes'][1]['parent']);
		self::assertFalse($facts['classes'][1]['conditional']);
		self::assertSame('G', $facts['classes'][2]['parent']);
		self::assertTrue($facts['classes'][2]['conditional']);
	}

	public function testOnlyLiteralAliasesAreReadAndEvalIsNot(): void
	{
		$facts = self::scan(<<<'PHP'
<?php
namespace App;
class_alias(A::class, 'App\B');
\class_alias('App\\A', "App\\C");
class_alias($x, 'Y');
$object->class_alias('X', 'Y');
eval('class Z {}');
PHP);

		self::assertSame([['App\A', 'App\B'], ['App\A', 'App\C']], $facts['aliases']);
		self::assertSame([], $facts['classes']);
		self::assertSame(['classes', 'aliases', 'doubles', 'unknownDoubles'], array_keys($facts));
	}

	public function testCodeThatCannotRunIsNotRead(): void
	{
		$facts = self::scan(<<<'PHP'
<?php
namespace App;
class_alias(NewName::class, OldName::class);
if (false) { class OldName extends NewName { public function m() {} } class_alias(A::class, B::class); }
if (0) { interface OldContract extends Contract {} }
if (FALSE) { trait OldTrait {} } elseif (!class_exists(Kept::class)) { class Kept {} }
if (\false) { class Fq {} }
if ($flag) { class Conditional {} }
$ok or exit;
if ($flag) return;
class Before {}
return;
class After {}
PHP);

		self::assertSame(['App\Kept', 'App\Conditional', 'App\Before'], array_column($facts['classes'], 'name'));
		self::assertSame([['App\NewName', 'App\OldName']], $facts['aliases']);
	}

	public function testABracedNamespaceEndsAtItsTopLevelExit(): void
	{
		$facts = self::scan(<<<'PHP'
<?php
namespace App {
	function f() { return; }
	class Kept {}
	exit(0);
	class Dead {}
}
namespace Other {
	class AlsoDead {}
}
PHP);

		self::assertSame(['App\Kept'], array_column($facts['classes'], 'name'));
	}

	public function testTestDoubles(): void
	{
		$facts = self::scan(<<<'PHP'
<?php
namespace Tests;
use App\Mailer;
use App\Contracts\Sender as S;
$this->createMock(Mailer::class);
$this->createStub(Mailer::class);
$this->createPartialMock(\App\A::class, ['helper']);
$this->createConfiguredMock(Mailer::class, ['send' => true]);
$this->getMockBuilder(Mailer::class)->disableOriginalConstructor()->getMock();
$this->getMockForAbstractClass(S::class);
$this->createMockForIntersectionOfInterfaces([S::class, \Countable::class]);
\Mockery::mock('App\Mailer[send], App\Contracts\Sender');
\Mockery::mock('overload:App\Mailer');
\Mockery::spy(Mailer::class);
\Mockery::namedMock('Fake', Mailer::class);
\Mockery::mock(new Mailer());
$this->prophesize(S::class);
$this->createMock($class);
$this->createMock(self::class);
$this->createMock(Mailer::class . 'x');
function createMock($class) {}
PHP);

		self::assertSame([
			['App\Mailer', 'createmock', 5],
			['App\Mailer', 'createstub', 6],
			['App\A', 'createpartialmock', 7],
			['App\Mailer', 'createconfiguredmock', 8],
			['App\Mailer', 'getmockbuilder', 9],
			['App\Contracts\Sender', 'getmockforabstractclass', 10],
			['App\Contracts\Sender', 'createmockforintersectionofinterfaces', 11],
			['Countable', 'createmockforintersectionofinterfaces', 11],
			['App\Mailer', 'mock', 12],
			['App\Contracts\Sender', 'mock', 12],
			['App\Mailer', 'mock', 13],
			['App\Mailer', 'spy', 14],
			['App\Mailer', 'namedmock', 15],
			['App\Mailer', 'mock', 16],
			['App\Contracts\Sender', 'prophesize', 17],
		], $facts['doubles']);
		self::assertSame([['createmock', 18], ['createmock', 19], ['createmock', 20]], $facts['unknownDoubles']);
	}

	/**
	 * @return Facts
	 */
	private static function scan(string $source): array
	{
		return DeclarationScanner::ofTokens(token_get_all($source));
	}

}
