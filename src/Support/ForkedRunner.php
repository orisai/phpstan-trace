<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use PHPStan\Process\CpuCoreCounter;
use RuntimeException;
use Throwable;
use function array_diff_key;
use function array_key_exists;
use function array_map;
use function count;
use function explode;
use function fclose;
use function fflush;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function ftruncate;
use function function_exists;
use function fwrite;
use function get_class;
use function getmypid;
use function implode;
use function in_array;
use function ini_get;
use function ini_set;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_string;
use function max;
use function min;
use function mkdir;
use function pcntl_fork;
use function pcntl_get_last_error;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function pcntl_wifsignaled;
use function pcntl_wtermsig;
use function posix_kill;
use function rename;
use function rewind;
use function serialize;
use function sprintf;
use function stream_get_contents;
use function trim;
use function uniqid;
use function unlink;
use function unserialize;
use const LOCK_EX;
use const LOCK_UN;
use const PCNTL_EINTR;
use const SIGKILL;
use const STDERR;
use const WNOHANG;

/**
 * Runs jobs in processes forked from this one, each taking the next job of a shared queue; the jobs of a worker that
 * died run once more in a quarter of the workers, then here; a result travels as a serialized scalar or array.
 */
final class ForkedRunner
{

	private ?int $workers;

	/** @var int|string */
	private $maximumProcesses;

	private CpuCoreCounter $cpuCoreCounter;

	private string $directory;

	private string $label;

	private ?ProcessTimeout $timeout;

	private ?ClassHierarchy $hierarchy;

	private ?PhpstanConfigSalt $salt;

	private ?int $resolvedWorkers = null;

	private bool $inWorker = false;

	private int $forks = 0;

	/** @var list<string> */
	private array $workerFailures = [];

	private int $redone = 0;

	/** @var list<array{workers: int, jobs: int}> */
	private array $rounds = [];

	private bool $killed = false;

	/** @var (callable(string): void)|null */
	private $notify = null;

	/** @var (callable(string, int, string): void)|null */
	private $workerFault = null;

	/**
	 * @param int|string $maximumProcesses
	 * @param ProcessTimeout|null $timeout null waits for the workers without a limit
	 * @param ClassHierarchy|null $hierarchy built before the first fork, so no worker builds it
	 * @param PhpstanConfigSalt|null $salt computed before the first fork, so no worker reads every file for it
	 */
	public function __construct(
		?int $workers,
		$maximumProcesses,
		CpuCoreCounter $cpuCoreCounter,
		string $directory,
		string $label,
		?ProcessTimeout $timeout = null,
		?ClassHierarchy $hierarchy = null,
		?PhpstanConfigSalt $salt = null
	)
	{
		$this->workers = $workers;
		$this->maximumProcesses = $maximumProcesses;
		$this->cpuCoreCounter = $cpuCoreCounter;
		$this->directory = $directory;
		$this->label = $label;
		$this->timeout = $timeout;
		$this->hierarchy = $hierarchy;
		$this->salt = $salt;
	}

	public function getWorkers(): int
	{
		if ($this->inWorker || !self::canFork()) {
			return 1;
		}

		return $this->resolvedWorkers ??= BuildProcesses::count(
			$this->workers,
			$this->maximumProcesses,
			$this->cpuCoreCounter,
		);
	}

	/** The workers worth forking for a number of jobs: none below two, so the caller keeps its own serial path. */
	public function workersFor(int $jobs, int $jobsPerWorker = 1): int
	{
		return BuildProcesses::worthFor($this->getWorkers(), $jobs, $jobsPerWorker);
	}

	public function getForks(): int
	{
		return $this->forks;
	}

	/**
	 * @return list<string>
	 */
	public function getWorkerFailures(): array
	{
		return $this->workerFailures;
	}

	/**
	 * @return list<array{workers: int, jobs: int}> the forked rounds of every run, a second one for the jobs of workers
	 *     that died in the first
	 */
	public function getRounds(): array
	{
		return $this->rounds;
	}

	public function getRedone(): int
	{
		return $this->redone;
	}

	/**
	 * @param callable(string): void $notify
	 */
	public function notifyWith(callable $notify): void
	{
		$this->notify = $notify;
	}

	/**
	 * @param (callable(string $job, int $worker, string $resultFile): void)|null $fault
	 */
	public function injectWorkerFault(?callable $fault): void
	{
		$this->workerFault = $fault;
	}

	/**
	 * Runs the jobs in that many workers, and $meanwhile in this process while they run; with fewer than two workers
	 * everything runs here, $meanwhile first.
	 *
	 * @template T
	 * @param list<string> $jobs
	 * @param callable(string): T $work
	 * @param (callable(): void)|null $meanwhile
	 * @return array<string, T> in the order of $jobs
	 * @throws WorkerTimedOut
	 */
	public function run(array $jobs, callable $work, int $workers, ?callable $meanwhile = null): array
	{
		$workers = min($workers, $this->getWorkers(), count($jobs));
		if ($workers < 2) {
			if ($meanwhile !== null) {
				$meanwhile();
			}

			$results = [];
			foreach ($jobs as $job) {
				$results[$job] = $work($job);
			}

			return $results;
		}

		if ($this->hierarchy !== null) {
			$this->hierarchy->build();
		}

		if ($this->salt !== null) {
			$this->salt->get();
		}

		if (!is_dir($this->directory)) {
			@mkdir($this->directory, 0777, true);
		}

		[$found, $died, $failures] = $this->round($jobs, $work, $workers, $meanwhile, 0);
		$retried = count($died);
		$retryWorkers = 0;
		if ($died !== []) {
			$retryWorkers = min(max(1, intdiv($workers, 4)), $retried);
			[$foundAgain, , $failuresAgain] = $this->round($died, $work, $retryWorkers, null, $workers);
			$found += $foundAgain;
			foreach ($failuresAgain as $failure) {
				$failures[] = $failure;
			}
		}

		$missing = [];
		foreach ($jobs as $job) {
			if (!array_key_exists($job, $found)) {
				$missing[] = $job;
			}
		}

		if ($failures !== []) {
			$this->reportFailures($failures, $retried, $retryWorkers, count($missing));
		}

		foreach ($missing as $job) {
			$found[$job] = $work($job);
			$this->redone++;
		}

		$results = [];
		foreach ($jobs as $job) {
			$results[$job] = $found[$job];
		}

		/** @var array<string, T> $results */
		return $results;
	}

	/**
	 * Runs the jobs in that many forked workers, numbered after $numbered.
	 *
	 * @param list<string> $jobs
	 * @param callable(string): mixed $work
	 * @param (callable(): void)|null $meanwhile
	 * @return array{array<string, mixed>, list<string>, list<string>} the results, the jobs left by a worker that died
	 *     (not those of a worker that reported an error) and the failures
	 */
	private function round(array $jobs, callable $work, int $workers, ?callable $meanwhile, int $numbered): array
	{
		$prefix = $this->directory . '/' . getmypid() . '-' . uniqid('', true);
		$counter = $prefix . '.next';
		file_put_contents($counter, '0');
		$children = [];
		$statuses = [];
		$byWorker = [];
		$errored = [];
		$failures = [];
		try {
			for ($index = $numbered + 1; $index <= $numbered + $workers; $index++) {
				$pid = pcntl_fork();
				if ($pid === -1) {
					break; // @codeCoverageIgnore the OS refuses the fork
				}

				if ($pid === 0) {
					$this->child($jobs, $work, $counter, self::resultFile($prefix, $index), $index);
				}

				$children[$index] = $pid;
				$this->forks++;
			}

			if ($meanwhile !== null) {
				$meanwhile();
			}
		} finally {
			$this->rounds[] = ['workers' => count($children), 'jobs' => count($jobs)];
			$timedOut = $this->wait($children, $prefix, $statuses);
			foreach ($children as $index => $pid) {
				$failure = $this->collect(
					$statuses[$index] ?? 0,
					self::resultFile($prefix, $index),
					$byWorker,
					$errored,
					$index,
				);
				if ($failure !== null) {
					$failures[] = $failure;
				}
			}

			@unlink($counter);
		}

		if ($timedOut !== null) {
			throw WorkerTimedOut::of($this->label, 'forked', $jobs[$timedOut[0]] ?? null, $timedOut[1]);
		}

		$found = [];
		$died = [];
		foreach ($jobs as $job) {
			foreach ($byWorker as $workerResults) {
				if (array_key_exists($job, $workerResults)) {
					$found[$job] = $workerResults[$job];

					continue 2;
				}
			}

			if (!array_key_exists($job, $errored)) {
				$died[] = $job;
			}
		}

		return [$found, $died, $failures];
	}

	/**
	 * Waits until every worker ended; the first to spend too long on a job ends them all.
	 *
	 * @param array<int, int> $children
	 * @param array<int, int> $statuses the wait status of each worker
	 * @return array{int, float}|null the job a worker spent too long on, -1 before its first, and the timeout
	 */
	private function wait(array $children, string $prefix, array &$statuses): ?array
	{
		$files = [];
		foreach ($children as $index => $pid) {
			$files[$index] = self::progressFile(self::resultFile($prefix, $index));
		}

		$seconds = $this->timeout !== null ? $this->timeout->getSeconds() : null;
		$timedOut = (new WorkerWatch($seconds))->wait(
			$files,
			static function (int $index) use ($children, &$statuses): bool {
				$reaped = pcntl_waitpid($children[$index], $status, WNOHANG);
				if ($reaped === 0 || ($reaped === -1 && pcntl_get_last_error() === PCNTL_EINTR)) {
					return false;
				}

				$statuses[$index] = is_int($status) ? $status : 0;

				return true;
			},
		);
		if ($timedOut === null || $seconds === null) {
			return null;
		}

		$job = WorkerWatch::reported($files[$timedOut]) ?? -1;
		$running = array_diff_key($children, $statuses);
		foreach ($running as $pid) {
			posix_kill($pid, SIGKILL);
		}

		foreach ($running as $index => $pid) {
			do {
				$reaped = pcntl_waitpid($pid, $status);
			} while ($reaped === -1 && pcntl_get_last_error() === PCNTL_EINTR);

			$statuses[$index] = is_int($status) ? $status : 0;
		}

		return [$job, $seconds];
	}

	private static function resultFile(string $prefix, int $index): string
	{
		return $prefix . '-' . $index . '.ser';
	}

	private static function progressFile(string $resultFile): string
	{
		return $resultFile . '.progress';
	}

	private static function canFork(): bool
	{
		if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid') || !function_exists('posix_kill')) {
			return false;
		}

		$disabled = array_map(
			static fn (string $name): string => trim($name),
			explode(',', (string) ini_get('disable_functions')),
		);

		return !in_array('pcntl_fork', $disabled, true)
			&& !in_array('pcntl_waitpid', $disabled, true)
			&& !in_array('posix_kill', $disabled, true);
	}

	/**
	 * @param list<string> $jobs
	 * @param callable(string): mixed $work
	 * @param list<string> $taken
	 * @return array<string, mixed>
	 */
	private static function drain(
		array $jobs,
		callable $work,
		string $counter,
		string $progressFile,
		array &$taken
	): array
	{
		$results = [];
		while (($job = $jobs[$next = self::take($counter)] ?? null) !== null) {
			WorkerWatch::report($progressFile, $next);
			$taken[] = $job;
			$results[$job] = $work($job);
		}

		return $results;
	}

	private static function take(string $counter): int
	{
		$handle = fopen($counter, 'c+');
		if ($handle === false) {
			throw new RuntimeException(sprintf('Cannot open %s.', $counter)); // @codeCoverageIgnore IO: no counter file
		}

		try {
			flock($handle, LOCK_EX);
			$next = (int) stream_get_contents($handle);
			rewind($handle);
			ftruncate($handle, 0);
			fwrite($handle, (string) ($next + 1));
			fflush($handle);
			flock($handle, LOCK_UN);
		} finally {
			fclose($handle);
		}

		return $next;
	}

	/**
	 * @param list<string> $jobs
	 * @param callable(string): mixed $work
	 * @return never
	 */
	private function child(array $jobs, callable $work, string $counter, string $resultFile, int $index): void
	{
		$this->inWorker = true;

		// Siblings filling the shared OPcache at once corrupt their heaps (seen on PHP 7.4 under PHPStan's restart,
		// which enables it on CLI); what the main process cached before the fork stays in use.
		ini_set('opcache.enable', '0');

		$fault = $this->workerFault;
		if ($fault !== null) {
			$work = static function (string $job) use ($work, $fault, $index, $resultFile) {
				$fault($job, $index, $resultFile);

				return $work($job);
			};
		}

		$taken = [];
		try {
			$data = ['results' => self::drain($jobs, $work, $counter, self::progressFile($resultFile), $taken)];
		} catch (Throwable $e) {
			$data = [
				'error' => sprintf(
					'%s: %s in %s:%d',
					get_class($e),
					$e->getMessage(),
					$e->getFile(),
					$e->getLine(),
				),
				'jobs' => $taken,
			];
		}

		$temporary = $resultFile . '.tmp';
		if (@file_put_contents($temporary, serialize($data)) !== false) {
			@rename($temporary, $resultFile);
		}

		if (function_exists('orisai_trace_before_forked_exit')) {
			orisai_trace_before_forked_exit();
		}

		// Ends the copy of the main process without its shutdown functions and destructors.
		// @codeCoverageIgnoreStart runs after the coverage hook recorded the worker
		posix_kill((int) getmypid(), SIGKILL);

		exit(1);
		// @codeCoverageIgnoreEnd
	}

	/**
	 * @param array<int, array<string, mixed>> $byWorker
	 * @param array<string, true> $errored
	 */
	private function collect(
		int $status,
		string $resultFile,
		array &$byWorker,
		array &$errored,
		int $index
	): ?string
	{
		$contents = is_file($resultFile) ? @file_get_contents($resultFile) : false;
		@unlink($resultFile);
		@unlink($resultFile . '.tmp');
		@unlink(self::progressFile($resultFile));
		$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : false;
		if (is_array($data) && isset($data['results']) && is_array($data['results'])) {
			/** @var array<string, mixed> $results */
			$results = $data['results'];
			$byWorker[$index] = $results;

			return null;
		}

		if (is_array($data) && isset($data['error']) && is_string($data['error'])) {
			foreach (is_array($data['jobs'] ?? null) ? $data['jobs'] : [] as $job) {
				if (is_string($job)) {
					$errored[$job] = true;
				}
			}

			return sprintf('worker %d: %s', $index, $data['error']);
		}

		if (pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL) {
			$this->killed = true;
		}

		$how = pcntl_wifexited($status)
			? 'exited with status ' . pcntl_wexitstatus($status)
			: (pcntl_wifsignaled($status) ? 'was killed by signal ' . pcntl_wtermsig($status) : 'stopped');

		return sprintf('worker %d %s without a result', $index, $how);
	}

	/**
	 * @param non-empty-list<string> $failures
	 */
	private function reportFailures(array $failures, int $retried, int $retryWorkers, int $redone): void
	{
		$first = $this->workerFailures === [];
		foreach ($failures as $failure) {
			$this->workerFailures[] = $failure;
		}

		if (!$first) {
			return;
		}

		$message = sprintf(
			"%s: %s (%s); %s.%s\n",
			$this->label,
			count($failures) === 1 ? 'a forked worker failed' : count($failures) . ' forked workers failed',
			implode('; ', $failures),
			$retried > 0
				? sprintf(
					'%d job(s) ran again in %d worker(s), the main process redid %d',
					$retried,
					$retryWorkers,
					$redone,
				)
				: sprintf('the main process redid the %d job(s) left without a result', $redone),
			$this->killed ? BuildProcesses::hintOfKilled() : '',
		);
		if ($this->notify !== null) {
			($this->notify)($message);
		} else {
			fwrite(STDERR, $message);
		}
	}

}
