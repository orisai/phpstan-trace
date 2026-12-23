<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\ForkedRunner;
use OriPhpstan\Trace\Support\ProcessTimeout;
use OriPhpstan\Trace\Support\SpawnedRunner;
use PHPStan\Parallel\ParallelAnalyser;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Testing\PHPStanTestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * The build before the analysis follows the parallel.* settings of PHPStan, in the runners of a dependent too.
 */
final class ParallelSettingsTest extends PHPStanTestCase
{

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/Spawned/parallel-settings.neon'];
	}

	public function testIsTheTimeoutOfPhpstansAnalysisWorkers(): void
	{
		$analyserClass = ParallelAnalyser::class; // @phpstan-ignore phpstanApi.classConstant
		$analyser = self::getContainer()->getByType($analyserClass);
		$timeout = self::getContainer()->getByType(ProcessTimeout::class);

		self::assertSame(1_234.5, $timeout->getSeconds());
		self::assertSame(self::property($analyser, 'processTimeout'), $timeout->getSeconds());
	}

	public function testATimeoutBelowTheLeastOfPhpstanIsRaisedAsPhpstanRaisesIt(): void
	{
		$constructor = new ReflectionClass(ParallelAnalyser::class); // @phpstan-ignore phpstanApi.classConstant

		self::assertSame(
			$constructor->getConstant('DEFAULT_TIMEOUT'),
			ProcessTimeout::ofParallelAnalysis(1.0)->getSeconds(),
		);
		self::assertSame(1_800.0, ProcessTimeout::ofParallelAnalysis(1_800.0)->getSeconds());
	}

	public function testEveryRunnerOfTheContainerHasIt(): void
	{
		$timeout = self::getContainer()->getByType(ProcessTimeout::class);

		foreach (
			['orisai.trace.forkedRunner', 'orisai.trace.spawnedRunner', 'dependentForked', 'dependentSpawned'] as $name
		) {
			$runner = self::getContainer()->getService($name);
			self::assertTrue($runner instanceof ForkedRunner || $runner instanceof SpawnedRunner);
			self::assertSame($timeout, self::property($runner, 'timeout'), $name);
		}
	}

	public function testTheRunnersOfTheCoreTakeTheProcessesOfTheAnalysis(): void
	{
		foreach (['orisai.trace.forkedRunner', 'orisai.trace.spawnedRunner'] as $name) {
			$runner = self::getContainer()->getService($name);
			self::assertTrue($runner instanceof ForkedRunner || $runner instanceof SpawnedRunner);
			self::assertNull(self::property($runner, 'workers'), $name);
			self::assertSame(8, self::property($runner, 'maximumProcesses'), $name);
		}
	}

	public function testTheLoadLimitLeavesTheBuildAsManyProcessesAsTheAnalysis(): void
	{
		$cores = self::getContainer()->getByType(CpuCoreCounter::class); // @phpstan-ignore phpstanApi.classConstant
		self::assertSame(1, $cores->getNumberOfCpuCores()); // @phpstan-ignore phpstanApi.method

		foreach (['orisai.trace.forkedRunner', 'dependentForked'] as $name) {
			$runner = self::getContainer()->getService($name);
			self::assertInstanceOf(ForkedRunner::class, $runner);
			self::assertSame($cores, self::property($runner, 'cpuCoreCounter'));
			self::assertSame(1, $runner->getWorkers(), $name);
		}
	}

	/**
	 * @return mixed
	 */
	private static function property(object $object, string $name)
	{
		$property = new ReflectionProperty($object, $name);
		$property->setAccessible(true);

		return $property->getValue($object);
	}

}
