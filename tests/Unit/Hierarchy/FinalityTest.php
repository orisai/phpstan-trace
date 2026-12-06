<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy;

use ArrayObject;
use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Hierarchy\ClassHierarchyValueExtension;
use OriPhpstan\Trace\Hierarchy\Finality;
use OriPhpstan\Trace\Hierarchy\FinalityAnswer;
use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\Hierarchy\ScannedFiles;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\ScanExcluders;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\AbstractOne;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Base;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Faked;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Mocked;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Plain;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Sealed;

final class FinalityTest extends PHPStanTestCase
{

	private const FIXTURES = __DIR__ . '/Fixtures/Finality';

	/**
	 * @return iterable<string, array{string, bool, class-string, string|null, string, string|null}>
	 */
	public static function provideAnswers(): iterable
	{
		foreach ([true, false] as $counted) {
			$label = $counted ? 'counted' : 'not counted';

			yield "closed, $label: a class nothing extends" => ['closed', $counted, Plain::class, 'helper', FinalityAnswer::CLOSED, null];
			yield "closed, $label: a class a production subclass extends" => [
				'closed',
				$counted,
				Base::class,
				null,
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
			];

			yield "closed, $label: a method a production subclass overrides" => [
				'closed',
				$counted,
				Base::class,
				'helper',
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
			];

			yield "closed, $label: a method no subclass overrides" => ['closed', $counted, Base::class, 'other', FinalityAnswer::CLOSED, null];
			yield "closed, $label: a final class" => ['closed', $counted, Sealed::class, 'helper', FinalityAnswer::KEYWORD, null];
			yield "closed, $label: a final method" => ['closed', $counted, Mocked::class, 'sealed', FinalityAnswer::KEYWORD, null];
			yield "closed, $label: a private method" => ['closed', $counted, Mocked::class, 'own', FinalityAnswer::KEYWORD, null];
			yield "closed, $label: an abstract class" => [
				'closed',
				$counted,
				AbstractOne::class,
				'helper',
				FinalityAnswer::OPEN,
				FinalityAnswer::NOT_A_CLASS,
			];

			yield "closed, $label: a class outside the scanned files" => [
				'closed',
				$counted,
				ArrayObject::class,
				null,
				FinalityAnswer::OPEN,
				FinalityAnswer::NOT_SCANNED,
			];

			yield "open, $label: a class nothing extends" => [
				'open',
				$counted,
				Plain::class,
				'helper',
				FinalityAnswer::OPEN,
				FinalityAnswer::LIBRARY,
			];

			yield "open, $label: a final class" => ['open', $counted, Sealed::class, null, FinalityAnswer::KEYWORD, null];
		}

		yield 'closed, counted: a mocked class' => ['closed', true, Mocked::class, 'helper', FinalityAnswer::OPEN, FinalityAnswer::DOUBLED];
		yield 'closed, not counted: a mocked class' => ['closed', false, Mocked::class, 'helper', FinalityAnswer::CLOSED_TESTS_UNCOUNTED, null];
		yield 'closed, counted: a method a hand-written double overrides' => [
			'closed',
			true,
			Faked::class,
			'helper',
			FinalityAnswer::OPEN,
			FinalityAnswer::EXTENDED,
		];

		yield 'closed, counted: a method the hand-written double keeps' => ['closed', true, Faked::class, 'kept', FinalityAnswer::CLOSED, null];
		yield 'closed, counted: a class a hand-written double extends' => [
			'closed',
			true,
			Faked::class,
			null,
			FinalityAnswer::OPEN,
			FinalityAnswer::EXTENDED,
		];

		yield 'closed, not counted: a method a hand-written double overrides' => [
			'closed',
			false,
			Faked::class,
			'helper',
			FinalityAnswer::CLOSED_TESTS_UNCOUNTED,
			null,
		];

		yield 'closed, not counted: a method the hand-written double keeps' => ['closed', false, Faked::class, 'kept', FinalityAnswer::CLOSED, null];
	}

	/**
	 * @dataProvider provideAnswers
	 */
	public function testAnswers(
		string $projectType,
		bool $counted,
		string $class,
		?string $method,
		string $kind,
		?string $reason
	): void
	{
		$reflection = $this->createReflectionProvider();
		$finality = $this->finality($projectType, $counted);
		$classReflection = $reflection->getClass($class);
		$answer = $method === null
			? $finality->ofClass($classReflection, self::FIXTURES . '/App/Consumer.php')
			: $finality->ofMethod($classReflection, $method, self::FIXTURES . '/App/Consumer.php');

		self::assertSame([$kind, $reason], [$answer->getKind(), $answer->getReason()]);
	}

	public function testTestCodeSeesItsOwnDoublesWhenTheyAreNotCounted(): void
	{
		$reflection = $this->createReflectionProvider();
		$finality = $this->finality('closed', false);
		$mocked = $reflection->getClass(Mocked::class);
		$faked = $reflection->getClass(Faked::class);
		$test = self::FIXTURES . '/Tests/MockedUsage.php';

		self::assertSame(FinalityAnswer::DOUBLED, $finality->ofMethod($mocked, 'helper', $test)->getReason());
		self::assertSame(FinalityAnswer::EXTENDED, $finality->ofMethod($faked, 'helper', $test)->getReason());
		self::assertSame(FinalityAnswer::CLOSED, $finality->ofMethod($faked, 'kept', $test)->getKind());
		self::assertSame(
			[ClassHierarchyValueExtension::class, 'tests\oriphpstan\trace\unit\hierarchy\fixtures\finality\app\mocked' . Finality::TESTS],
			$finality->dependency($mocked, $test),
		);
		self::assertSame(
			[ClassHierarchyValueExtension::class, 'tests\oriphpstan\trace\unit\hierarchy\fixtures\finality\app\mocked'],
			$finality->dependency($mocked, self::FIXTURES . '/App/Consumer.php'),
		);
	}

	public function testTheTipsSayWhatTheyAssume(): void
	{
		$reflection = $this->createReflectionProvider();
		$plain = $reflection->getClass(Plain::class);
		$mocked = $reflection->getClass(Mocked::class);

		self::assertSame(
			'Closed project: no subclass of ' . Plain::class . ' overrides helper().',
			$this->finality('closed', true)->ofMethod($plain, 'helper')->getTip(),
		);
		self::assertSame(
			'Closed project: no class extends ' . Plain::class . '.',
			$this->finality('closed', true)->ofClass($plain)->getTip(),
		);
		self::assertSame(
			'Closed project: no subclass of ' . Mocked::class . ' overrides helper(). Its test doubles are not counted.',
			$this->finality('closed', false)->ofMethod($mocked, 'helper')->getTip(),
		);
		self::assertNull($this->finality('closed', true)->ofMethod($mocked, 'sealed')->getTip());
	}

	private function finality(string $projectType, bool $counted): Finality
	{
		$packageType = new PackageType($projectType === 'closed' ? 'closed' : 'open');
		$testCode = new TestCode(
			null,
			[self::FIXTURES . '/Tests'],
			$packageType,
			ProjectInstalledVersions::fromRawData([], 'none'),
			self::FIXTURES,
		);

		return new Finality(
			$packageType,
			new ClassHierarchy(
				new ScannedFiles([self::FIXTURES . '/App', self::FIXTURES . '/Tests'], ScanExcluders::of()),
				new HierarchyFactsStore(),
				$testCode,
			),
			$this->createReflectionProvider(),
			$testCode,
			$counted,
		);
	}

}
