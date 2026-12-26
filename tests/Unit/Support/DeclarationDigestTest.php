<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\DeclarationDigest;
use OriPhpstan\Trace\Support\TokenFactsStore;
use PHPStan\Dependency\ExportedNodeFetcher;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function json_encode;
use function sprintf;
use function str_replace;
use function token_get_all;
use const JSON_THROW_ON_ERROR;
use const PHP_VERSION_ID;

/** Two contents of one digest declare the same to PHPStan, and an edited body or comment keeps the digest. */
final class DeclarationDigestTest extends PHPStanTestCase
{

	private const Code = <<<'PHP'
<?php
namespace App;

use function strlen;

const LIMIT = 3;
define('App\FLAG', true);
$state = 1;

/** @return int */
function sum(int $a, int &$b = LIMIT): int
{
	// a comment
	$text = "a{$a} ${b}";
	if ($a > 1) {
		return $a;
	}

	return strlen($text);
}

if (!function_exists('App\later')) {
	function later() { return 1; }
}

abstract class Counter
{
	private $count = 0;

	public function __construct(private int $step = 1)
	{
		$this->count = 1;
	}

	/** @return static */
	final public function &add(array $by = ['a' => 1]): self
	{
		$add = fn (int $c) => $c + self::class;
		return $this;
	}

	abstract protected function reset(): void;

	public static function list(): \Generator { yield 1; }

	private function hidden() { return func_get_args(); }
}
PHP;

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideEditsOfABody(): iterable
	{
		yield 'a comment' => ['// a comment', "/* another\n\n comment */"];
		yield 'a comment outside a body' => ['const LIMIT', "\n// the limit\nconst LIMIT"];
		yield 'a statement' => ['return $a;', 'return $a + sum(1, 2);'];
		yield 'a string with braces' => ['"a{$a} ${b}"', '"{$a[0]}}} {"'];
		yield 'a body of a conditional function' => ['return 1;', "return '}';"];
		yield 'a method' => ['return $this;', 'return new static(...[]);'];
		yield 'a closure in a method' => ['return $this;', '$f = function () { return 1; }; return $f();'];
		yield 'the name of a class' => ['return $this;', 'return $this->of(self::class);'];
		yield 'the constructor' => ['$this->count = 1;', "\$this->count = 'a';"];
		yield 'another yield' => ['yield 1;', 'yield from [1, 2];'];
		yield 'other arguments' => ['return func_get_args();', '$n = \func_num_args(); return $n;'];
	}

	/**
	 * @dataProvider provideEditsOfABody
	 */
	public function testAnEditOfABodyKeepsTheDigest(string $code, string $edited): void
	{
		$before = self::digest(self::Code);
		self::assertNotSame(DeclarationDigest::NONE, $before);
		self::assertStringContainsString($code, self::Code);
		$after = str_replace($code, $edited, self::Code);

		self::assertSame($before, self::digest($after));
		self::assertSame($this->exported(self::Code), $this->exported($after));
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideEditsOfADeclaration(): iterable
	{
		yield 'a parameter' => ['int $a,', 'string $a,'];
		yield 'by reference' => ['int &$b', 'int $b'];
		yield 'a default' => ['&$b = LIMIT', '&$b = 2'];
		yield 'a return type' => ['LIMIT): int', 'LIMIT): ?int'];
		yield 'returning a reference' => ['function &add', 'function add'];
		yield 'a PHPDoc' => ['/** @return int */', '/** @return positive-int */'];
		yield 'the lines of a PHPDoc' => ['/** @return static */', "/** Adds\n@return static */"];
		yield 'the name' => ['function sum', 'function total'];
		yield 'a constant' => ['LIMIT = 3', 'LIMIT = 4'];
		yield 'a defined constant' => ["FLAG', true", "FLAG', false"];
		yield 'an import' => ['use function strlen;', 'use function strrev;'];
		yield 'top-level code' => ['$state = 1;', "\$state = 'a';"];
		yield 'the condition of a function' => ["!function_exists('App\\later')", 'PHP_VERSION_ID < 80000'];
		yield 'a private property' => ['$count = 0', '$count = null'];
		yield 'a promoted property' => ['private int $step', 'public int $step'];
		yield 'a modifier' => ['final public function', 'public function'];
		yield 'an added method' => ['abstract protected', "public function more(): int { return 1; }\n\n\tabstract protected"];
		yield 'a removed function' => ['function later() { return 1; }', ''];
		yield 'a function becoming variadic' => ['return $a;', 'return func_get_args();'];
		yield 'a function becoming variadic by a qualified name' => ['return $a;', 'return \FUNC_GET_ARG(1);'];
		yield 'a method no longer variadic' => ['return func_get_args();', 'return [];'];
		yield 'a function becoming a generator' => ['return $a;', 'yield $a;'];
		yield 'a generator no more' => ['yield 1;', 'return x();'];
		yield 'a function declared in a body' => ['return $a;', 'function inner() { return 1; }'];
		yield 'a class declared in a body' => ['return $a;', 'class Inner {}'];
		yield 'an anonymous class in a body' => ['return $a;', 'return new class {};'];
		yield 'a constant defined in a body' => ['return $a;', "define('INNER', 1);"];
	}

	/**
	 * @dataProvider provideEditsOfADeclaration
	 */
	public function testAnEditOfADeclarationChangesTheDigest(string $code, string $edited): void
	{
		self::assertStringContainsString($code, self::Code);

		self::assertNotSame(self::digest(self::Code), self::digest(str_replace($code, $edited, self::Code)));
	}

	public function testABodyDeclaringASymbolIsKept(): void
	{
		$code = '<?php function f() { %s return 1; }';
		foreach (['class A { const B = 1; }', 'interface A { const B = 1; }', "define('B' . '= 1', 1);", 'function g(int $a = 1) {}'] as $declared) {
			$before = sprintf($code, $declared);
			self::assertNotSame(self::digest($before), self::digest(str_replace('1;', '2;', $before)), $declared);
			self::assertNotSame(self::digest($before), self::digest(str_replace('= 1', '= 2', $before)), $declared);
		}
	}

	public function testABodyWhoseClosuresMayTakeItsYieldOrArgumentsIsKept(): void
	{
		self::assertNotSame(
			self::digest('<?php function f() { $f = function () { yield 1; }; }'),
			self::digest('<?php function f() { g(function () { yield 1; }); }'),
		);
		self::assertNotSame(
			self::digest('<?php function f() { return fn () => yield 1; }'),
			self::digest('<?php function f() { fn () => 1; yield 1; }'),
		);
	}

	public function testAValueOfALineIsKept(): void
	{
		foreach (['const A = __LINE__;', '$a = new class {};', '$a = new class (1) extends B {};'] as $code) {
			self::assertNotSame(self::digest("<?php $code"), self::digest("<?php \n$code"), $code);
		}

		self::assertSame(self::digest('<?php $a = new A(A::class);'), self::digest("<?php \n\$a = new A(A::class);"));
		self::assertSame(
			self::digest('<?php function f() { return __LINE__; }'),
			self::digest("<?php \nfunction f() { return __LINE__; }"),
		);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideFilesWithoutADigest(): iterable
	{
		yield 'a trait' => ['<?php trait T { public function a() { return 1; } }'];
		yield 'an alias a body may use' => ['<?php use function func_get_args as all; function a() { return 1; }'];
		yield 'data after the code' => ["<?php function a() { return 1; }\n__halt_compiler();data"];
		yield 'a body without an end' => ['<?php function a() { return 1;'];
	}

	/**
	 * @dataProvider provideFilesWithoutADigest
	 */
	public function testAFileWithoutADigest(string $code): void
	{
		self::assertSame(DeclarationDigest::NONE, self::digest($code));
	}

	public function testAnAttributeIsADeclaration(): void
	{
		$before = self::digest("<?php\n#[A(1)] function a() { return 1; }\n");
		if (PHP_VERSION_ID < 80_000) {
			self::assertSame(DeclarationDigest::NONE, $before, 'a comment that hides the line');
			self::assertSame(
				DeclarationDigest::NONE,
				self::digest("<?php function a() {\n#[A] function () {}; }\nfunction b() {} }"),
			);

			return;
		}

		self::assertNotSame($before, self::digest("<?php\n#[A(2)] function a() { return 1; }\n"));
		self::assertSame($before, self::digest("<?php\n#[A(1)] function a() { return 2; }\n"));
	}

	public function testWhatOnlyLooksLikeAFunction(): void
	{
		foreach (
			[
				'if (A::FUNCTION & f($x)) { %s; }',
				'use function A\{f, g}; { %s; }',
				'$f = function () { %s; };',
				'$f = function &() use ($a): int { %s; };',
				'class A { const FUNCTION = 1; public $a { get { %s; } } }',
			] as $code
		) {
			self::assertNotSame(
				self::digest('<?php ' . sprintf($code, 'a()')),
				self::digest('<?php ' . sprintf($code, 'b()')),
				$code,
			);
		}
	}

	private static function digest(string $code): string
	{
		$tokens = @token_get_all($code);

		return DeclarationDigest::ofTokens($tokens, TokenFactsStore::entryOf('', $tokens)[3]);
	}

	private function exported(string $code): string
	{
		$file = TempDirectory::path('declaration-digest') . '/Code.php';
		FileSystem::write($file, $code);
		try {
			return json_encode(
				self::getContainer()->getByType(ExportedNodeFetcher::class)->fetchNodes($file),
				JSON_THROW_ON_ERROR,
			);
		} finally {
			FileSystem::delete(TempDirectory::path('declaration-digest'));
		}
	}

}
