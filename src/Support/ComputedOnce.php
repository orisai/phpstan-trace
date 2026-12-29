<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function count;
use function fclose;
use function flock;
use function fopen;
use function sha1;
use function substr;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;

/**
 * Values a store on the disk shares between the processes of a run, each computed by the first process needing it while
 * the others wait for it (docs/internals/architecture.md#values-computed-once-across-the-processes).
 */
final class ComputedOnce
{

	private string $directory;

	/** @var array<int, resource> */
	private array $held = [];

	private int $waits = 0;

	private int $notWaiting = 0;

	public function __construct(string $directory)
	{
		$this->directory = $directory;
	}

	/**
	 * The stored value, else the computed one. A process computing another value here never waits.
	 *
	 * @template T
	 * @param string $key names the store and the value in it
	 * @param callable(): (array{T}|null) $stored null for a value the store does not hold
	 * @param callable(): T $compute computes the value and stores it, or leaves it out where it is not to be shared
	 * @return T
	 */
	public function get(string $key, callable $stored, callable $compute)
	{
		$found = $stored();
		if ($found !== null) {
			return $found[0];
		}

		$lock = $this->open($key);
		if ($lock === null) {
			return $compute();
		}

		$own = flock($lock, LOCK_EX | LOCK_NB);
		if (!$own && $this->mayWait()) {
			$this->waits++;
			flock($lock, LOCK_EX);
			fclose($lock);
			$found = $stored();

			return $found !== null ? $found[0] : $compute();
		}

		if (!$own) {
			fclose($lock);

			return $compute();
		}

		$at = count($this->held);
		$this->held[$at] = $lock;
		try {
			$found = $stored();

			return $found !== null ? $found[0] : $compute();
		} finally {
			unset($this->held[$at]);
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	/**
	 * Computes a value under a lock of its caller's own: the process waits for no other one here meanwhile.
	 *
	 * @template T
	 * @param callable(): T $compute
	 * @return T
	 */
	public function withoutWaiting(callable $compute)
	{
		$this->notWaiting++;
		try {
			return $compute();
		} finally {
			$this->notWaiting--;
		}
	}

	/** Whether a process may wait here for a value another one computes, also under a lock of a store's own. */
	public function mayWait(): bool
	{
		return $this->held === [] && $this->notWaiting === 0;
	}

	/** How many times this process waited for another one. */
	public function getWaits(): int
	{
		return $this->waits;
	}

	/**
	 * One of a fixed number of files, so nothing has to delete them.
	 *
	 * @return resource|null
	 */
	private function open(string $key)
	{
		StoreDirectory::create($this->directory);

		$lock = @fopen($this->directory . '/' . substr(sha1($key), 0, 3) . '.lock', 'c');

		return $lock !== false ? $lock : null;
	}

}
