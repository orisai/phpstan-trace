<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function array_key_exists;
use function clearstatcache;
use function count;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function hrtime;
use function is_file;
use function trim;
use function usleep;
use const FILE_APPEND;

/**
 * Waits for the workers of a build, each reporting the job it takes in a file of its own, and says which one spent
 * longer than the timeout on one job.
 *
 * @internal
 */
final class WorkerWatch
{

	private const PAUSE_MICROSECONDS = 10_000;

	private const NANOSECONDS = 1_000_000_000;

	private ?float $timeout;

	/** @var callable(): int */
	private $clock;

	/** @var callable(): void */
	private $pause;

	/**
	 * @param float|null $timeout seconds, null waits without a limit
	 * @param (callable(): int)|null $clock nanoseconds
	 * @param (callable(): void)|null $pause
	 */
	public function __construct(?float $timeout, ?callable $clock = null, ?callable $pause = null)
	{
		$this->timeout = $timeout;
		$this->clock = $clock ?? static fn (): int => (int) hrtime(true);
		$this->pause = $pause ?? static function (): void {
			usleep(self::PAUSE_MICROSECONDS);
		};
	}

	/** In a worker: it takes the job of that number. */
	public static function report(string $file, int $job): void
	{
		@file_put_contents($file, $job . "\n", FILE_APPEND);
	}

	/** The number of the job the worker took last, null before its first. */
	public static function reported(string $file): ?int
	{
		$contents = is_file($file) ? trim((string) @file_get_contents($file)) : '';
		if ($contents === '') {
			return null;
		}

		$jobs = explode("\n", $contents);

		return (int) $jobs[count($jobs) - 1];
	}

	/**
	 * @param array<int, string> $files the file each worker reports in
	 * @param callable(int): bool $ended whether a worker ended, not asked again once it did
	 * @return int|null the worker that timed out, null when every worker ended
	 */
	public function wait(array $files, callable $ended): ?int
	{
		$reported = [];
		$since = [];
		while (true) {
			foreach ($files as $worker => $file) {
				if ($ended($worker)) {
					unset($files[$worker]);

					continue;
				}

				if ($this->timeout === null) {
					continue;
				}

				clearstatcache(true, $file);
				$size = is_file($file) ? (int) filesize($file) : 0;
				$now = ($this->clock)();
				if (!array_key_exists($worker, $reported) || $reported[$worker] !== $size) {
					$reported[$worker] = $size;
					$since[$worker] = $now;
				} elseif ($now - $since[$worker] > $this->timeout * self::NANOSECONDS) {
					return $worker;
				}
			}

			if ($files === []) {
				return null;
			}

			($this->pause)();
		}
	}

}
