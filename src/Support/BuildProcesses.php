<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\Process\CpuCoreCounter;
use function intdiv;
use function is_int;
use function max;
use function min;

/**
 * How many processes a build runs in: orisai.trace.buildWorkers, or as many as PHPStan's parallel analysis takes.
 *
 * @internal
 */
final class BuildProcesses
{

	/** PHPStan\Parallel\Scheduler's cap of maximumNumberOfProcesses: auto. */
	private const AUTO_PROCESSES_LIMIT = 20;

	/**
	 * @param int|string $maximumProcesses
	 */
	public static function count(?int $workers, $maximumProcesses, CpuCoreCounter $cpuCoreCounter): int
	{
		if ($workers !== null) {
			return max(1, $workers);
		}

		// 'auto' (PHPStan's default) is a string: min() of an int and 'auto' is 0 on PHP 7.4.
		return max(1, min(
			$cpuCoreCounter->getNumberOfCpuCores(), // @phpstan-ignore phpstanApi.method (the count PHPStan's own workers take)
			is_int($maximumProcesses) ? $maximumProcesses : self::AUTO_PROCESSES_LIMIT,
		));
	}

	/** The workers worth starting for a number of jobs: none below two, so the caller keeps its own serial path. */
	public static function worthFor(int $processes, int $jobs, int $jobsPerWorker): int
	{
		$workers = min($processes, intdiv($jobs, max(1, $jobsPerWorker)));

		return $workers < 2 ? 1 : $workers;
	}

}
