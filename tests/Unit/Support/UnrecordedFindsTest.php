<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\AbsentSymbols;
use OriPhpstan\Trace\Support\InstalledPackages;
use OriPhpstan\Trace\Support\UnrecordedFinds;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\ReflectionProvider\MemoizingReflectionProvider;
use PHPStan\Testing\PHPStanTestCase;
use function array_column;
use function array_keys;

final class UnrecordedFindsTest extends PHPStanTestCase
{

	private const Named = [
		'class ' . InstalledPackages::class,
		'class ' . UnrecordedFinds::class,
		'class AbsentLookedFor',
	];

	private ValueDependencyCollector $collector;

	private ReflectionProvider $provider;

	private AbsentSymbols $absent;

	protected function setUp(): void
	{
		parent::setUp();
		$this->collector = self::getContainer()->getByType(ValueDependencyCollector::class);
		$this->provider = new MemoizingReflectionProvider(self::createReflectionProvider(), $this->collector);
		$this->absent = new AbsentSymbols(
			$this->provider,
			self::getParser(),
			new InstalledPackages(),
			new UnrecordedFinds($this->collector),
		);
	}

	public function testAFileDependsOnWhatIsAbsentOnly(): void
	{
		$this->collector->startFile(__FILE__);
		$this->provider->hasClass(InstalledPackages::class);

		self::assertSame(['class AbsentLookedFor'], array_keys($this->absent->among(self::Named)));

		self::assertSame(['class' => [InstalledPackages::class]], $this->collector->getFoundSymbols([], true));
		self::assertSame(['AbsentLookedFor'], array_column($this->collector->finishFile()['values'], 1));
	}

	public function testASymbolLookedUpAgainIsRecordedAgain(): void
	{
		$this->collector->startFile(__FILE__);
		$this->absent->among(self::Named);
		self::assertSame([], $this->collector->getFoundSymbols([], true));

		$this->provider->hasClass(UnrecordedFinds::class);

		self::assertSame(['class' => [UnrecordedFinds::class]], $this->collector->getFoundSymbols([], true));
		$this->collector->finishFile();
	}

	public function testARuleOnCollectedDataDependsOnWhatIsAbsentOnly(): void
	{
		$this->collector->startCollectedDataRule();
		$this->provider->hasClass(InstalledPackages::class);
		$this->absent->among(self::Named);

		self::assertSame(
			[InstalledPackages::class, 'AbsentLookedFor'],
			array_column($this->collector->getCollectedDataRuleValues(), 1),
		);
		$this->collector->finishCollectedDataRule();
	}

}
