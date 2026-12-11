<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Dispatch;

use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Dispatch\DeclarationMemo;
use OriPhpstan\Trace\Dispatch\DeclaredClasses;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Testing\PHPStanTestCase;
use stdClass;
use Tests\OriPhpstan\Trace\Unit\Fixtures\DeclaredReceivers;
use Tests\OriPhpstan\Trace\Unit\Fixtures\DeclaredTarget;
use function gc_collect_cycles;
use function spl_object_id;

final class DeclaredClassesIdentityTest extends PHPStanTestCase
{

	// The memo outlives the bodies of a trace: a body created later takes the identity of a freed one, and its answer is
	// its own, not the freed body's. The same expression is evaluated in both.
	public function testABodyTakingTheIdentityOfAFreedOneGetsItsOwnAnswer(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$class = $reflectionProvider->getClass(DeclaredReceivers::class);
		$memo = new DeclarationMemo();
		$read = new Variable('x');

		$freed = self::body(DeclaredTarget::class, $read);
		$id = spl_object_id($freed);
		self::assertSame(
			DeclaredTarget::class,
			self::name((new DeclaredClasses($reflectionProvider, $memo))->classOf($read, self::frame($class, $freed))),
		);
		unset($freed);
		gc_collect_cycles();

		$name = new Identifier('body');
		$taken = null;
		$bodies = [];
		for ($i = 0; $i < 1_000 && $taken === null; $i++) {
			$body = new ClassMethod($name);
			$bodies[] = $body;
			$taken = spl_object_id($body) === $id ? $body : null;
		}

		self::assertNotSame([], $bodies);
		self::assertNotNull($taken);
		$taken->stmts = self::body(stdClass::class, $read)->stmts;
		self::assertSame(
			stdClass::class,
			self::name((new DeclaredClasses($reflectionProvider, $memo))->classOf($read, self::frame($class, $taken))),
		);
	}

	// Within one trace the bodies it asked about stay alive, so none created later takes the identity of one.
	public function testABodyAskedAboutKeepsItsIdentityForTheTrace(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$class = $reflectionProvider->getClass(DeclaredReceivers::class);
		$declared = new DeclaredClasses($reflectionProvider);
		$read = new Variable('x');

		$body = self::body(DeclaredTarget::class, $read);
		$id = spl_object_id($body);
		self::assertSame(DeclaredTarget::class, self::name($declared->classOf($read, self::frame($class, $body))));
		unset($body);
		gc_collect_cycles();

		$name = new Identifier('probe');
		$taken = 0;
		$probes = [];
		for ($i = 0; $i < 1_000; $i++) {
			$probe = new ClassMethod($name);
			$probes[] = $probe;
			if (spl_object_id($probe) === $id) {
				$taken++;
			}
		}

		self::assertCount(1_000, $probes);
		self::assertSame(0, $taken);
	}

	/**
	 * @param class-string $assigned
	 */
	private static function body(string $assigned, Variable $read): ClassMethod
	{
		return new ClassMethod(new Identifier('body'), [
			'stmts' => [
				new Expression(new Assign(new Variable('x'), new New_(new FullyQualified($assigned)))),
				new Expression($read),
			],
		]);
	}

	private static function frame(ClassReflection $class, ClassMethod $body): Frame
	{
		return new Frame($class, $class, 'body', '', 'body', $body);
	}

	private static function name(?ClassReflection $class): ?string
	{
		return $class === null ? null : $class->getName();
	}

}
