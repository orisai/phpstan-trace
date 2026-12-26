<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Dispatch;

use OriPhpstan\Trace\Compose\ExpressionTypes;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Dispatch\DeclarationMemo;
use OriPhpstan\Trace\Dispatch\DeclaredClasses;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use Tests\OriPhpstan\Trace\Unit\Fixtures\DeclaredReceivers;
use Tests\OriPhpstan\Trace\Unit\Fixtures\DeclaredTarget;
use function array_merge;
use function range;
use function realpath;

final class ScriptReadFilesTest extends PHPStanTestCase
{

	private const Receivers = 500;

	/**
	 * A long script calls methods of locals only its scope types, and the type of each depends on every file the script
	 * includes: the reads keep one list of the files, not one of each expression.
	 */
	public function testTheReceiversOfAScriptShareTheListOfItsFiles(): void
	{
		$included = [];
		foreach (range(1, 300) as $number) {
			$included[] = '/included/' . $number . '.php';
		}

		$types = new class ($included) implements ExpressionTypes {

			/** @var list<string> */
			private array $files;

			/**
			 * @param list<string> $files
			 */
			public function __construct(array $files)
			{
				$this->files = $files;
			}

			/**
			 * @param list<string> $readSet
			 */
			public function typeOf(Expr $expr, Frame $frame, array &$readSet): Type
			{
				foreach ($this->files as $file) {
					$readSet[] = $file;
				}

				return new ObjectType(DeclaredTarget::class);
			}

		};

		$receivers = [];
		$statements = [];
		for ($i = 0; $i < self::Receivers; $i++) {
			$receiver = new Variable('local' . $i % 10);
			$receivers[] = $receiver;
			$statements[] = new Expression(new MethodCall($receiver, new Identifier('run')));
		}

		$reflectionProvider = self::createReflectionProvider();
		$class = $reflectionProvider->getClass(DeclaredReceivers::class);
		$script = new Function_(new Identifier('script'), ['stmts' => $statements]);
		$frame = new Frame($class, $class, '', '/script.php', 'script', $script, null, null, 'script');
		$memo = new DeclarationMemo();
		$expected = array_merge($included, [realpath(__DIR__ . '/../Fixtures/DeclaredTarget.php')]);
		foreach (['computed', 'from the memo'] as $case) {
			$declared = new DeclaredClasses(
				$reflectionProvider,
				$memo,
				$types,
				new VendorBoundary(static fn (string $file): bool => true),
			);
			foreach ($receivers as $receiver) {
				$found = $declared->classOf($receiver, $frame);
				self::assertNotNull($found, $case);
				self::assertSame(DeclaredTarget::class, $found->getName(), $case);
			}

			self::assertSame($expected, $declared->getReadFiles(), $case);
			self::assertSame(3, $memo->countLists(), 'none, the included files, those with the class');
		}
	}

}
