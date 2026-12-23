<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\BuildProcesses;
use PHPStan\Parallel\Scheduler;
use PHPStan\Process\CpuCoreCounter;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function array_map;
use function class_exists;
use function max;
use function range;

final class BuildProcessesTest extends BaseTestCase
{

	/**
	 * @param int|string $maximumProcesses
	 *
	 * @dataProvider provideMaximumProcesses
	 */
	public function testTakesAsManyProcessesAsPhpstansParallelAnalysis(int $cores, $maximumProcesses): void
	{
		self::assertSame(
			self::phpstanProcesses($cores, $maximumProcesses),
			BuildProcesses::count(null, $maximumProcesses, self::cores($cores)),
		);
	}

	/**
	 * @return iterable<string, array{int, int|string}>
	 */
	public static function provideMaximumProcesses(): iterable
	{
		yield 'auto on a machine past the cap' => [64, 'auto'];
		yield 'auto below the cap' => [4, 'auto'];
		yield 'a configured number below the cores' => [64, 3];
		yield 'a configured number above the cores' => [2, 8];
	}

	/**
	 * parallel.loadLimit is in the count the analysis's workers start from.
	 *
	 * @dataProvider provideLoadLimits
	 */
	public function testTakesTheCoresTheLoadLimitLeaves(?float $loadLimit): void
	{
		$cores = new CpuCoreCounter($loadLimit); // @phpstan-ignore phpstanApi.constructor
		$available = $cores->getNumberOfCpuCores(); // @phpstan-ignore phpstanApi.method
		$detected = $cores->getDetectedNumberOfCpuCores(); // @phpstan-ignore phpstanApi.method

		self::assertSame(self::phpstanProcesses($available, 1_000), BuildProcesses::count(null, 1_000, $cores));
		self::assertLessThanOrEqual(max(1, (int) ($detected * ($loadLimit ?? 1.0))), $available);
	}

	/**
	 * @return iterable<string, array{float|null}>
	 */
	public static function provideLoadLimits(): iterable
	{
		yield 'none' => [null];
		yield 'every core' => [1.0];
		yield 'half of the cores' => [0.5];
		yield 'one core' => [0.0];
	}

	public function testAForcedNumberIsTakenAsItIs(): void
	{
		self::assertSame(5, BuildProcesses::count(5, 'auto', self::cores(64)));
		self::assertSame(1, BuildProcesses::count(0, 'auto', self::cores(64)));
	}

	/**
	 * @param int|string $maximumProcesses
	 */
	private static function phpstanProcesses(int $cores, $maximumProcesses): int
	{
		$scheduler = new Scheduler( // @phpstan-ignore phpstanApi.constructor (the parallel analysis's own count)
			1,
			$maximumProcesses, // @phpstan-ignore argument.type
			1,
		);
		$files = array_map(static fn (int $i): string => 'file' . $i . '.php', range(1, $cores * 2));

		$size = static fn (): int => 1;
		$schedule = $scheduler->scheduleWork($cores, $files, $size); // @phpstan-ignore phpstanApi.method

		return $schedule->getNumberOfProcesses(); // @phpstan-ignore phpstanApi.method
	}

	private static function cores(int $count): CpuCoreCounter
	{
		$counterClass = new ReflectionClass(CpuCoreCounter::class); // @phpstan-ignore phpstanApi.classConstant
		$counter = $counterClass->newInstanceWithoutConstructor();
		$result = new ReflectionProperty(CpuCoreCounter::class, 'result'); // @phpstan-ignore phpstanApi.classConstant
		$type = $result->getType();
		self::assertInstanceOf(ReflectionNamedType::class, $type);
		$resultClass = $type->getName();
		self::assertTrue(class_exists($resultClass));
		$result->setAccessible(true);
		$result->setValue(
			$counter,
			(new ReflectionClass($resultClass))->newInstance(0, null, null, null, null, null, $count, $count),
		);

		return $counter;
	}

}
