<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Architecture;

use FilesystemIterator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function array_diff_key;
use function array_keys;
use function assert;
use function file_get_contents;
use function ksort;
use function str_replace;
use function strlen;
use function substr;

/**
 * Every method reading the arguments of a call asks first whether the call creates a closure (`f(...)`, `f(1, ?)`), or
 * is listed with why no such call reaches it.
 */
final class ArgumentReadsTest extends TestCase
{

	private const Message = '`f(...)` and `f(1, ?)` are call nodes that call nothing, with arguments that are no Arg: ask'
		. ' isPartialFunctionApplication() (true for both) before reading them, or list the method here with why none'
		. ' reaches it. isFirstClassCallable() is true for `f(...)` alone.';

	public function testArgumentsAreReadOfCallsOnly(): void
	{
		$unguarded = [];
		foreach (self::methods() as $name => $method) {
			if (self::readsArguments($method) && !self::calls($method, 'isPartialFunctionApplication')) {
				$unguarded[$name] = true;
			}
		}

		self::assertSame([], array_keys(array_diff_key($unguarded, self::guardedByCallers())), self::Message);
		self::assertSame(
			[],
			array_keys(array_diff_key(self::guardedByCallers(), $unguarded)),
			'Listed, but it reads no arguments or asks by itself.',
		);
	}

	public function testAFirstClassCallableIsToldApartOnlyWhereAPartialApplicationDiffers(): void
	{
		$asking = [];
		foreach (self::methods() as $name => $method) {
			if (self::calls($method, 'isFirstClassCallable')) {
				$asking[$name] = true;
			}
		}

		self::assertSame(array_keys(self::tellingApart()), array_keys($asking), self::Message);
	}

	private static function readsArguments(ClassMethod $method): bool
	{
		if (self::calls($method, 'getArgs')) {
			return true;
		}

		$read = (new NodeFinder())->findFirst(
			[$method],
			static fn (Node $node): bool => $node instanceof Expr\PropertyFetch
				&& $node->name instanceof Identifier
				&& $node->name->name === 'args',
		);
		$checked = (new NodeFinder())->findFirst(
			[$method],
			static fn (Node $node): bool => $node instanceof Expr\Instanceof_
				&& $node->class instanceof Name
				&& $node->class->getLast() === 'Arg',
		);

		return $read !== null && $checked === null;
	}

	private static function calls(ClassMethod $method, string $called): bool
	{
		return (new NodeFinder())->findFirst(
			[$method],
			static fn (Node $node): bool => $node instanceof Expr\MethodCall
				&& $node->name instanceof Identifier
				&& $node->name->name === $called,
		) !== null;
	}

	/**
	 * @return array<string, ClassMethod> by file and method
	 */
	private static function methods(): array
	{
		$root = __DIR__ . '/../../../src';
		$parser = (new ParserFactory())->createForNewestSupportedVersion();
		$methods = [];
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		);
		foreach ($files as $file) {
			assert($file instanceof SplFileInfo);
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
			$nodes = $parser->parse((string) file_get_contents($file->getPathname())) ?? [];
			foreach ((new NodeFinder())->findInstanceOf($nodes, ClassMethod::class) as $method) {
				$methods[$path . '::' . $method->name->name] = $method;
			}
		}

		ksort($methods);

		return $methods;
	}

	/**
	 * @return array<string, string> method => why only a real call reaches it
	 */
	private static function guardedByCallers(): array
	{
		return [
			'Compose/CallableComposition.php::keptCallables' => 'of a call site of the program, which holds real calls only',
			'Compose/CallableComposition.php::rebinds' => 'of a call site of the program, which holds real calls only',
			'Compose/CallableComposition.php::userFunction' => 'of a call site of the program, which holds real calls only',
			'Compose/Composer.php::appendedHandlers' => 'of a call site of the program, which holds real calls only',
			'Compose/Composer.php::cloneWith' => 'of a call site of the program, which holds real calls only',
			'Compose/Composer.php::escapingArguments' => 'of a call site of the program, which holds real calls only',
			'Compose/Composer.php::event' => 'of a call site of the program, which holds real calls only',
			'Compose/Composer.php::handlers' => 'of a call site of the program, which holds real calls only',
			'Compose/Composer.php::internalHanded' => 'of a call site of the program, which holds real calls only',
			'Compose/Composer.php::nativeHanded' => 'of a call site of the program, which holds real calls only',
			'Debug/TraceDump.php::dump' => 'TraceDumpRule asks',
			'Dispatch/ArgumentPassing.php::signatures' => 'of a call site of the program, which holds real calls only',
			'Facts/ObjectFlow.php::cloneWith' => 'operation() asks',
		];
	}

	/**
	 * @return array<string, string> method => what a partial application differs in there
	 */
	private static function tellingApart(): array
	{
		return [
			'Ir/CallableCreation.php::calledValue' => 'the created closure is the callable itself',
			'Ir/PartialApplication.php::applies' => 'it fixes or reorders arguments',
		];
	}

}
