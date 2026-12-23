<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\Parallel\Scheduler;
use PHPStan\Process\CpuCoreCounter;
use ReflectionClass;
use function intdiv;
use function is_int;
use function max;
use function min;
use function sprintf;

/**
 * How many processes a build runs in: orisai.trace.buildWorkers, or as many as PHPStan's parallel analysis takes.
 *
 * @internal
 */
final class BuildProcesses
{

	/**
	 * @param int|string $maximumProcesses
	 */
	public static function count(?int $workers, $maximumProcesses, CpuCoreCounter $cpuCoreCounter): int
	{
		if ($workers !== null) {
			return max(1, $workers);
		}

		$cores = $cpuCoreCounter->getNumberOfCpuCores(); // @phpstan-ignore phpstanApi.method (the count PHPStan's own workers take)
		// 'auto' (PHPStan's default) is a string: min() of an int and 'auto' is 0 on PHP 7.4.
		$limit = is_int($maximumProcesses) ? $maximumProcesses : self::autoProcessesLimit();

		return max(1, $limit !== null ? min($cores, $limit) : $cores);
	}

	/** The cap PHPStan's Scheduler puts on maximumNumberOfProcesses: auto, null without one. */
	private static function autoProcessesLimit(): ?int
	{
		$scheduler = new ReflectionClass(Scheduler::class); // @phpstan-ignore phpstanApi.classConstant
		$limit = $scheduler->getConstant('AUTO_PROCESSES_LIMIT');

		return is_int($limit) ? $limit : null;
	}

	/** The workers worth starting for a number of jobs: none below two, so the caller keeps its own serial path. */
	public static function worthFor(int $processes, int $jobs, int $jobsPerWorker): int
	{
		$workers = min($processes, intdiv($jobs, max(1, $jobsPerWorker)));

		return $workers < 2 ? 1 : $workers;
	}

	/** What to do about a worker killed by signal 9, for the report of its failure. */
	public static function hintOfKilled(?int $workers): string
	{
		return ' A worker killed by signal 9 usually means the machine ran out of memory; ' . ($workers === null
			? 'a lower parallel.maximumNumberOfProcesses of PHPStan needs less.'
			: sprintf('fewer than the %d workers configured need less.', $workers));
	}

}
