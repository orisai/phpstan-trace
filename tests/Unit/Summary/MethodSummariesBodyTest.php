<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Summary;

use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Passing\PassingBodies;
use function assert;
use function realpath;

final class MethodSummariesBodyTest extends PHPStanTestCase
{

	public function testTheBodyOfADeclarationIsTheNodeItIsWrittenAs(): void
	{
		require_once __DIR__ . '/../Fixtures/Passing/PassingBodies.php';
		$reflectionProvider = self::createReflectionProvider();
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$summaries = new MethodSummaries($parser);
		$file = realpath(__DIR__ . '/../Fixtures/Passing/PassingBodies.php');
		$class = $reflectionProvider->getClass(PassingBodies::class);

		$function = $summaries->bodyOf(
			$reflectionProvider->getFunction(
				new Name('Tests\OriPhpstan\Trace\Unit\Fixtures\Passing\passingBody'),
				null,
			),
		);
		self::assertNotNull($function);
		self::assertSame($file, realpath($function[0]));
		self::assertInstanceOf(Function_::class, $function[1]);
		self::assertSame(1, self::assigned($function[1]->stmts));

		$method = $summaries->bodyOf($class->getNativeMethod('body'));
		self::assertNotNull($method);
		self::assertSame(3, self::assigned($method[1]->stmts ?? []));

		$trait = $summaries->bodyOf($class->getNativeMethod('traitBody'));
		self::assertNotNull($trait);
		self::assertSame(2, self::assigned($trait[1]->stmts ?? []));

		self::assertNull($summaries->bodyOf($class->getNativeMethod('bodiless')), 'an abstract method');
		self::assertNull(
			$summaries->bodyOf($reflectionProvider->getFunction(new Name('sort'), null)),
			'an internal function',
		);
	}

	/**
	 * @param array<mixed> $stmts
	 */
	private static function assigned(array $stmts): ?int
	{
		$stmt = $stmts[0] ?? null;
		if (!$stmt instanceof Expression || !$stmt->expr instanceof Assign || !$stmt->expr->expr instanceof Int_) {
			return null;
		}

		return $stmt->expr->expr->value;
	}

}
