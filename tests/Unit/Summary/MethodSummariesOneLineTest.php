<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Summary;

use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use function assert;

final class MethodSummariesOneLineTest extends PHPStanTestCase
{

	private const File = __DIR__ . '/Fixtures/OneLine/OneLine.php';

	private const Classes = 'Tests\\OriPhpstan\\Trace\\Unit\\Summary\\Fixtures\\OneLine\\';

	public function testEachClassOfOneLineHasItsOwnMethod(): void
	{
		$summaries = $this->summaries();

		self::assertSame(1, $this->returnedBy($summaries, 5, self::Classes . 'First'));
		self::assertSame(2, $this->returnedBy($summaries, 5, self::Classes . 'Second'));
		self::assertSame(2, $this->returnedBy($summaries, 5, '\\' . self::Classes . 'Second'));
		self::assertNotSame(
			$summaries->of($this->node($summaries->methodNode(self::File, 5, 'run', self::Classes . 'First'))),
			$summaries->of($this->node($summaries->methodNode(self::File, 5, 'run', self::Classes . 'Second'))),
		);
	}

	public function testATraitMethodIsTheMethodOfEveryClassUsingIt(): void
	{
		$summaries = $this->summaries();

		self::assertSame(3, $this->returnedBy($summaries, 7, self::Classes . 'UsesShared'));
		self::assertSame(3, $this->returnedBy($summaries, 7, self::Classes . 'AlsoUsesShared'));
		self::assertSame(3, $this->returnedBy($summaries, 7, self::Classes . 'Shared'));
		self::assertSame(4, $this->returnedBy($summaries, 7, self::Classes . 'Other'));
	}

	public function testAnEnumIsAClassOfItsOwn(): void
	{
		$summaries = $this->summaries();

		self::assertSame(5, $this->returnedBy($summaries, 9, self::Classes . 'Suit'));
		self::assertSame(6, $this->returnedBy($summaries, 9, self::Classes . 'BesideEnum'));
	}

	public function testAnAnonymousClassBesideANamedOne(): void
	{
		$summaries = $this->summaries();

		self::assertSame(7, $this->returnedBy($summaries, 11, self::Classes . 'Named'));
		self::assertSame(8, $this->returnedBy($summaries, 11, 'class@anonymous'));
	}

	public function testTwoAnonymousClassesOfOneLineAreNeitherOne(): void
	{
		self::assertNull($this->summaries()->methodNode(self::File, 13, 'run', 'class@anonymous'));
	}

	public function testEachClassOfOneLineHasItsOwnPropertyHook(): void
	{
		$summaries = $this->summaries();

		self::assertSame(11, $this->returnedBy($summaries, 15, self::Classes . 'Hooked', '$value::get'));
		self::assertSame(12, $this->returnedBy($summaries, 15, self::Classes . 'HookedToo', '$value::get'));
	}

	public function testNoMethodOfThatNameOrClass(): void
	{
		$summaries = $this->summaries();

		self::assertNull($summaries->methodNode(self::File, 5, 'stop', self::Classes . 'First'));
		self::assertNull($summaries->methodNode(self::File, 5, 'run', self::Classes . 'Named'));
		self::assertNull($summaries->methodNode(self::File, 6, 'run', self::Classes . 'First'));
	}

	private function summaries(): MethodSummaries
	{
		$parser = self::getContainer()->getService('php8Parser');
		assert($parser instanceof Parser);

		return new MethodSummaries($parser);
	}

	private function node(?ClassMethod $method): ClassMethod
	{
		self::assertNotNull($method);

		return $method;
	}

	private function returnedBy(MethodSummaries $summaries, int $line, string $class, string $name = 'run'): int
	{
		return $this->returned($summaries->methodNode(self::File, $line, $name, $class));
	}

	private function returned(?ClassMethod $method): int
	{
		$return = $this->node($method)->stmts[0] ?? null;
		self::assertInstanceOf(Return_::class, $return);
		self::assertInstanceOf(Int_::class, $return->expr);

		return $return->expr->value;
	}

}
