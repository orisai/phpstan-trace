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
use OriPhpstan\Trace\Support\SentText;
use OriPhpstan\Trace\Support\TestCode;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\ScanExcluders;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\AbstractBase;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\AbstractOne;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\AliasedBase;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Base;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Concrete;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Contract;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Faked;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Mixin;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Mocked;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Plain;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Renamed;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\RenamedOld;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Sealed;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Unimplemented;
use function array_column;
use function json_decode;
use function json_encode;
use function substr;
use const PHP_VERSION_ID;

final class FinalityTest extends PHPStanTestCase
{

	private const FIXTURES = __DIR__ . '/Fixtures/Finality';

	/**
	 * @return iterable<string, array{string, bool, class-string, string|null, string, string|null}>
	 */
	public static function provideAnswers(): iterable
	{
		foreach (self::closedAnswers() as $label => $case) {
			yield $label => $case;

			[, $counted, $class, $member, $kind, $reason] = $case;
			[$openKind, $openReason] = self::inOpenProject($kind, $reason);

			yield 'open' . substr($label, 6) => ['open', $counted, $class, $member, $openKind, $openReason];
		}
	}

	/**
	 * @return iterable<string, array{string, bool, class-string, string|null, string, string|null}>
	 */
	private static function closedAnswers(): iterable
	{
		foreach ([true, false] as $counted) {
			$label = $counted ? 'counted' : 'not counted';

			// An eval and a class_alias() of a name it cannot read (Evaluated.php) are not read.
			yield "closed, $label: a class nothing extends" => ['closed', $counted, Plain::class, 'helper', FinalityAnswer::CLOSED, null];

			yield "closed, $label: a method a subclass of a literal class_alias() overrides" => [
				'closed',
				$counted,
				AliasedBase::class,
				'helper',
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
			];

			// RenamedOld is an alias of Renamed; its declaration under `if (false)` never runs.
			yield "closed, $label: a method only a declaration that never runs overrides" => [
				'closed',
				$counted,
				Renamed::class,
				'helper',
				FinalityAnswer::CLOSED,
				null,
			];

			yield "closed, $label: a method asked through the alias of its class" => [
				'closed',
				$counted,
				RenamedOld::class,
				'helper',
				FinalityAnswer::CLOSED,
				null,
			];

			yield "closed, $label: the alias of a class nothing extends" => [
				'closed',
				$counted,
				RenamedOld::class,
				null,
				FinalityAnswer::CLOSED,
				null,
			];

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
			yield "closed, $label: an abstract class nothing extends" => [
				'closed',
				$counted,
				AbstractOne::class,
				'helper',
				FinalityAnswer::CLOSED,
				null,
			];

			yield "closed, $label: an abstract class a subclass extends" => [
				'closed',
				$counted,
				AbstractBase::class,
				null,
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
			];

			yield "closed, $label: a method of an abstract class a subclass overrides" => [
				'closed',
				$counted,
				AbstractBase::class,
				'helper',
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
			];

			yield "closed, $label: a method of an abstract class no subclass overrides" => [
				'closed',
				$counted,
				AbstractBase::class,
				'kept',
				FinalityAnswer::CLOSED,
				null,
			];

			yield "closed, $label: an abstract method a subclass implements" => [
				'closed',
				$counted,
				AbstractBase::class,
				'run',
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
			];

			yield "closed, $label: an interface a class implements" => [
				'closed',
				$counted,
				Contract::class,
				null,
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
			];

			yield "closed, $label: a method an implementation inherits from outside the interface" => [
				'closed',
				$counted,
				Contract::class,
				'run',
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
			];

			yield "closed, $label: an interface nothing implements" => [
				'closed',
				$counted,
				Unimplemented::class,
				'run',
				FinalityAnswer::CLOSED,
				null,
			];

			yield "closed, $label: a trait" => ['closed', $counted, Mixin::class, 'helper', FinalityAnswer::OPEN, FinalityAnswer::NOT_A_CLASS];

			yield "closed, $label: a class outside the scanned files" => [
				'closed',
				$counted,
				ArrayObject::class,
				null,
				FinalityAnswer::OPEN,
				FinalityAnswer::NOT_SCANNED,
			];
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
	 * @return iterable<string, array{string, bool, class-string, string, string, string|null}>
	 */
	public static function provideConstantAnswers(): iterable
	{
		foreach (self::closedConstantAnswers() as $label => $case) {
			yield $label => $case;

			[, $counted, $class, $member, $kind, $reason] = $case;
			[$openKind, $openReason] = self::inOpenProject($kind, $reason);

			yield 'open' . substr($label, 6) => ['open', $counted, $class, $member, $openKind, $openReason];
		}
	}

	/**
	 * @return iterable<string, array{string, bool, class-string, string, string, string|null}>
	 */
	private static function closedConstantAnswers(): iterable
	{
		foreach ([true, false] as $counted) {
			$label = $counted ? 'counted' : 'not counted';

			yield "closed, $label: a constant no subclass redeclares" => ['closed', $counted, Plain::class, 'NAME', FinalityAnswer::CLOSED, null];
			yield "closed, $label: a constant only a declaration that never runs redeclares" => [
				'closed',
				$counted,
				RenamedOld::class,
				'NAME',
				FinalityAnswer::CLOSED,
				null,
			];

			yield "closed, $label: a constant of an abstract class a subclass redeclares" => [
				'closed',
				$counted,
				AbstractBase::class,
				'NAME',
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
			];

			yield "closed, $label: a constant of an abstract class no subclass redeclares" => [
				'closed',
				$counted,
				AbstractBase::class,
				'KEPT',
				FinalityAnswer::CLOSED,
				null,
			];

			yield "closed, $label: a constant of a mocked class (a generated double redeclares none)" => [
				'closed',
				$counted,
				Mocked::class,
				'NAME',
				FinalityAnswer::CLOSED,
				null,
			];

			yield "closed, $label: a private constant" => ['closed', $counted, Mocked::class, 'OWN', FinalityAnswer::KEYWORD, null];

			// Before PHP 8.1 an interface's constant is final.
			yield "closed, $label: an interface constant an implementation could redeclare" => [
				'closed',
				$counted,
				Contract::class,
				'NAME',
				PHP_VERSION_ID >= 80_100 ? FinalityAnswer::CLOSED : FinalityAnswer::KEYWORD,
				null,
			];
		}
	}

	/**
	 * Evidence of a subclass answers the same in an open project; its absence is no proof there (LIBRARY).
	 *
	 * @return array{string, string|null}
	 */
	private static function inOpenProject(string $kind, ?string $reason): array
	{
		return $kind === FinalityAnswer::CLOSED || $kind === FinalityAnswer::CLOSED_TESTS_UNCOUNTED
			? [FinalityAnswer::OPEN, FinalityAnswer::LIBRARY]
			: [$kind, $reason];
	}

	/**
	 * @dataProvider provideConstantAnswers
	 */
	public function testConstantAnswers(
		string $projectType,
		bool $counted,
		string $class,
		string $constant,
		string $kind,
		?string $reason
	): void
	{
		$reflection = $this->createReflectionProvider();
		$answer = $this->finality($projectType, $counted)
			->ofConstant($reflection->getClass($class), $constant, self::FIXTURES . '/App/Consumer.php');

		self::assertSame([$kind, $reason], [$answer->getKind(), $answer->getReason()]);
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

	public function testTheHierarchyOfAClassWithItsDependencies(): void
	{
		$reflection = $this->createReflectionProvider();
		$finality = $this->finality('closed', true);
		$base = $reflection->getClass(AbstractBase::class);
		$consumer = self::FIXTURES . '/App/Consumer.php';

		$answer = $finality->hierarchyOf($base, $consumer);
		self::assertNotNull($answer);
		self::assertSame([Concrete::class], array_column($answer->getConcreteSubclasses(), 'name'));
		self::assertSame(
			[Concrete::class],
			array_column($finality->writersOf($base, 'written', $consumer) ?? [], 'name'),
		);
		self::assertSame([], $finality->writersOf($base, 'other', $consumer));
		self::assertSame(
			[
				ClassHierarchyValueExtension::class,
				'tests\oriphpstan\trace\unit\hierarchy\fixtures\finality\app\abstractbase' . Finality::TESTS . Finality::WRITES,
			],
			$finality->dependency($base, $consumer, true),
		);

		self::assertNull($finality->hierarchyOf($reflection->getClass(Sealed::class), $consumer));
		self::assertNull($finality->hierarchyOf($reflection->getClass(Mixin::class), $consumer));
		self::assertNull($finality->hierarchyOf($reflection->getClass(ArrayObject::class), $consumer));
		$open = $this->finality('open', true);
		$openAnswer = $open->hierarchyOf($base, $consumer);
		self::assertNotNull($openAnswer);
		self::assertSame([Concrete::class], array_column($openAnswer->getConcreteSubclasses(), 'name'));
		self::assertSame(
			[Concrete::class],
			array_column($open->writersOf($base, 'written', $consumer) ?? [], 'name'),
		);
		self::assertSame($finality->dependency($base, $consumer), $open->dependency($base, $consumer));
	}

	public function testAnAliasIsAnsweredAsItsOriginal(): void
	{
		$reflection = $this->createReflectionProvider();
		$finality = $this->finality('closed', true);
		$old = $reflection->getClass(RenamedOld::class);
		$consumer = self::FIXTURES . '/App/Consumer.php';

		self::assertSame(Renamed::class, $finality->canonicalName(RenamedOld::class));
		self::assertSame(Plain::class, $finality->canonicalName(Plain::class));
		self::assertSame(Renamed::class, $finality->canonicalClass($old)->getName());
		self::assertSame(Plain::class, $finality->canonicalClass($reflection->getClass(Plain::class))->getName());
		self::assertSame(
			'Closed project: no subclass of ' . Renamed::class . ' overrides helper().',
			$finality->ofMethod($old, 'helper', $consumer)->getTip(),
		);
		$answer = $finality->hierarchyOf($old, $consumer);
		self::assertNotNull($answer);
		self::assertSame(Renamed::class, ($answer->getDeclaration() ?? [])['name'] ?? null);
		self::assertSame([], $answer->getSubclasses());
		self::assertSame(
			[ClassHierarchyValueExtension::class, 'tests\oriphpstan\trace\unit\hierarchy\fixtures\finality\app\renamedold' . Finality::TESTS],
			$finality->dependency($old, $consumer),
		);
		self::assertSame(
			[ClassHierarchyValueExtension::class, 'tests\oriphpstan\trace\unit\hierarchy\fixtures\finality\app\renamedold' . Finality::ALIASES],
			$finality->aliasDependency(RenamedOld::class),
		);
	}

	public function testTheKeyOfANameThatIsNotValidUtf8ReachesTheMainProcess(): void
	{
		$key = $this->finality('closed', true)->aliasDependency("App\\M\xECsto")[1];

		self::assertSame($key, json_decode((string) json_encode($key), true));
		self::assertSame("app\\m\xECsto" . Finality::ALIASES, SentText::decode($key));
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
		self::assertSame(
			'Closed project: no subclass of ' . AbstractBase::class . ' redeclares KEPT.',
			$this->finality('closed', true)->ofConstant($reflection->getClass(AbstractBase::class), 'KEPT')->getTip(),
		);
		self::assertSame(
			'Closed project: no class implements ' . Unimplemented::class . '.',
			$this->finality('closed', true)->ofMethod($reflection->getClass(Unimplemented::class), 'run')->getTip(),
		);
		self::assertSame(
			'Closed project: no class extends ' . AbstractOne::class . '.',
			$this->finality('closed', true)->ofClass($reflection->getClass(AbstractOne::class))->getTip(),
		);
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
