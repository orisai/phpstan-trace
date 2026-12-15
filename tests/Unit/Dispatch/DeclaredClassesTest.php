<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Dispatch;

use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Dispatch\DeclarationMemo;
use OriPhpstan\Trace\Dispatch\DeclaredClasses;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\DeclaredReceivers;
use Tests\OriPhpstan\Trace\Unit\Fixtures\DeclaredTarget;
use function assert;
use function realpath;
use function sort;

final class DeclaredClassesTest extends PHPStanTestCase
{

	public function testTheDeclaredClassOfEachKindOfReceiverAlsoFromTheMemo(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$class = $reflectionProvider->getClass(DeclaredReceivers::class);
		$file = realpath(__DIR__ . '/../Fixtures/DeclaredReceivers.php');
		self::assertNotFalse($file);
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$node = (new MethodSummaries($parser))->methodNode(
			$file,
			(int) $class->getNativeReflection()->getMethod('cases')->getStartLine(),
			'cases',
			DeclaredReceivers::class,
		);
		self::assertNotNull($node);
		$probe = (new NodeFinder())->findFirst(
			$node->stmts ?? [],
			static fn ($inner): bool => $inner instanceof StaticCall
				&& $inner->name instanceof Identifier
				&& $inner->name->toString() === 'probe',
		);
		self::assertInstanceOf(StaticCall::class, $probe);

		$memo = new DeclarationMemo();
		$frame = new Frame($class, $class, 'cases', $file, 'cases', $node);
		foreach ([new DeclaredClasses($reflectionProvider, $memo), new DeclaredClasses(
			$reflectionProvider,
			$memo,
		)] as $declared) {
			$classes = [];
			foreach ($probe->getArgs() as $arg) {
				$found = $declared->classOf($arg->value, $frame);
				$classes[] = $found === null ? null : $found->getName();
			}

			$this->assertCases($classes, $declared, $file);
		}
	}

	/**
	 * @param list<string|null> $classes
	 */
	private function assertCases(array $classes, DeclaredClasses $declared, string $file): void
	{
		self::assertSame(
			[
				DeclaredTarget::class,
				null,
				DeclaredTarget::class,
				DeclaredTarget::class,
				DeclaredTarget::class,
				null,
				DeclaredTarget::class,
				DeclaredTarget::class,
				null,
				DeclaredTarget::class,
				null,
				DeclaredTarget::class,
				DeclaredTarget::class,
				DeclaredTarget::class,
				null,
				DeclaredTarget::class,
				null,
				null,
				null,
				DeclaredTarget::class,
				DeclaredTarget::class,
			],
			$classes,
		);

		$files = $declared->getReadFiles();
		sort($files);
		self::assertSame(
			[$file, realpath(__DIR__ . '/../Fixtures/DeclaredTarget.php')],
			$files,
		);
	}

}
