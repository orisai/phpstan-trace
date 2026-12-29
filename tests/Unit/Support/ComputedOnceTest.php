<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\ComputedOnce;
use OriPhpstan\Trace\Support\ForkedRunner;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Testing\PHPStanTestCase;
use RuntimeException;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function fclose;
use function file;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function function_exists;
use function getmypid;
use function is_file;
use function mkdir;
use function posix_kill;
use function touch;
use function usleep;
use const FILE_APPEND;
use const LOCK_EX;
use const SIGKILL;

final class ComputedOnceTest extends PHPStanTestCase
{

	private string $directory;

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = TempDirectory::path('computed-once');
		mkdir($this->directory, 0777, true);
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
		parent::tearDown();
	}

	public function testAStoredValueIsReadWithoutALock(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');

		self::assertNull($once->get('key', static fn (): array => [null], static fn (): string => 'computed'));
		self::assertDirectoryDoesNotExist($this->directory . '/locks');
	}

	public function testAValueNotStoredIsComputedEachTime(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');
		$computed = 0;
		$compute = static function () use (&$computed): int {
			return ++$computed;
		};

		self::assertSame(1, $once->get('key', static fn (): ?array => null, $compute));
		self::assertSame(2, $once->get('key', static fn (): ?array => null, $compute));
		self::assertSame(0, $once->getWaits());
	}

	public function testAValueAskingForItselfIsComputedInside(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');
		$none = static fn (): ?array => null;
		$computed = [];
		$once->get('key', $none, static function () use ($once, $none, &$computed): bool {
			$computed[] = 'outer';

			return $once->get('key', $none, static function () use (&$computed): bool {
				$computed[] = 'inner';

				return true;
			});
		});

		self::assertSame(['outer', 'inner'], $computed);
		self::assertSame(0, $once->getWaits());
	}

	public function testAProcessMayWaitOnlyWhereItComputesNoValue(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');
		$mayWait = static fn (): bool => $once->mayWait();

		self::assertTrue($mayWait());
		self::assertFalse($once->get('key', static fn (): ?array => null, $mayWait));
		self::assertFalse($once->withoutWaiting($mayWait));
		self::assertTrue($mayWait());
	}

	public function testAFailedComputationFreesTheValue(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');
		$other = new ComputedOnce($this->directory . '/locks');
		$none = static fn (): ?array => null;
		$failed = null;
		try {
			$once->get('key', $none, fn (): string => $this->fails());
		} catch (RuntimeException $e) {
			$failed = $e->getMessage();
		}

		$other->get('key', $none, fn (): string => $this->store('key', 'value'));

		self::assertSame('failed', $failed);
		self::assertCount(1, $this->computed());
		self::assertSame(0, $other->getWaits());
	}

	public function testADirectoryThatCannotBeCreatedLeavesTheValueComputed(): void
	{
		touch($this->directory . '/file');
		$once = new ComputedOnce($this->directory . '/file/locks');
		$once->get('key', static fn (): ?array => null, fn (): string => $this->store('key', 'value'));

		self::assertCount(1, $this->computed());
	}

	/** Every process has found the value missing before one computes it. */
	public function testProcessesNeedingAValueAtTheSameTimeComputeItOnce(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');
		$results = $this->runner()->run(
			['a', 'b', 'c'],
			function (string $job) use ($once): string {
				$asked = 0;

				return $once->get(
					'key',
					function () use ($job, &$asked): ?array {
						if (++$asked === 1) {
							$this->meet($job, ['a', 'b', 'c']);

							return null;
						}

						return $this->stored('key');
					},
					fn (): string => $this->store('key', 'value'),
				);
			},
			3,
		);

		self::assertSame(['a' => 'value', 'b' => 'value', 'c' => 'value'], $results);
		self::assertCount(1, $this->computed());
	}

	public function testAProcessWaitingForAValueNotStoredComputesItItself(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');
		$results = $this->runner()->run(
			['a', 'b'],
			function (string $job) use ($once): string {
				$this->meet($job, ['a', 'b']);

				return $once->get('key', static fn (): ?array => null, function () use ($job): string {
					file_put_contents($this->directory . '/computed', $job . "\n", FILE_APPEND | LOCK_EX);

					return $job;
				});
			},
			2,
		);

		self::assertSame(['a' => 'a', 'b' => 'b'], $results);
		self::assertCount(2, $this->computed());
	}

	/** Two values asking for each other, each computed first by another process. */
	public function testProcessesComputingValuesOfACycleNeverWaitForEachOther(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');
		$results = $this->runner()->run(
			['a', 'b'],
			fn (string $job): array => [
				$once->get($job, fn (): ?array => $this->stored($job), function () use ($once, $job): string {
					$this->meet($job, ['a', 'b']);
					$other = $job === 'a' ? 'b' : 'a';
					$inner = $once->get($other, static fn (): ?array => null, static fn (): string => 'cut ' . $other);

					return $this->store($job, $job . ' of ' . $inner);
				}),
				$once->getWaits(),
			],
			2,
		);

		self::assertSame(['a' => ['a of cut b', 0], 'b' => ['b of cut a', 0]], $results);
	}

	/** A process holding a lock of its own needs a value the other one computes, and that one needs the lock. */
	public function testAProcessHoldingALockOfItsOwnWaitsForNoValue(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');
		$none = static fn (): ?array => null;
		$results = $this->runner()->run(
			['own', 'value'],
			function (string $job) use ($once, $none): string {
				if ($job === 'own') {
					$lock = $this->lock();
					$value = $once->withoutWaiting(function () use ($once, $none, $job): string {
						$this->meet($job, ['own', 'value']);

						return $once->get('key', $none, static fn (): string => 'computed itself');
					});
					fclose($lock);

					return $value;
				}

				return $once->get('key', $none, function () use ($job): string {
					$this->meet($job, ['own', 'value']);
					fclose($this->lock());

					return 'computed';
				});
			},
			2,
		);

		self::assertSame(['own' => 'computed itself', 'value' => 'computed'], $results);
	}

	public function testAKilledProcessFreesTheValue(): void
	{
		$once = new ComputedOnce($this->directory . '/locks');
		$runner = $this->runner();
		$results = $runner->run(
			['a', 'b'],
			fn (string $job): string => $once->get('key', fn (): ?array => $this->stored('key'), function (): string {
				if (!is_file($this->directory . '/killed')) {
					touch($this->directory . '/killed');
					posix_kill((int) getmypid(), SIGKILL);
				}

				return $this->store('key', 'value');
			}),
			2,
		);

		self::assertSame(['a' => 'value', 'b' => 'value'], $results);
		self::assertCount(1, $this->computed());
	}

	/**
	 * Lets the process go on once every other one came here too.
	 *
	 * @param list<string> $all
	 */
	private function meet(string $job, array $all): void
	{
		touch($this->directory . '/met-' . $job);
		foreach ($all as $other) {
			while (!is_file($this->directory . '/met-' . $other)) {
				usleep(1_000);
			}
		}
	}

	/**
	 * @return resource
	 */
	private function lock()
	{
		$lock = fopen($this->directory . '/own.lock', 'c');
		self::assertNotFalse($lock);
		flock($lock, LOCK_EX);

		return $lock;
	}

	private function fails(): string
	{
		throw new RuntimeException('failed');
	}

	private function store(string $key, string $value): string
	{
		file_put_contents($this->directory . '/computed', $key . "\n", FILE_APPEND | LOCK_EX);
		file_put_contents($this->directory . '/value-' . $key, $value);

		return $value;
	}

	/**
	 * @return array{string}|null
	 */
	private function stored(string $key): ?array
	{
		$file = $this->directory . '/value-' . $key;

		return is_file($file) ? [(string) file_get_contents($file)] : null;
	}

	/**
	 * @return list<string>
	 */
	private function computed(): array
	{
		$lines = file($this->directory . '/computed');

		return $lines !== false ? $lines : [];
	}

	private function runner(): ForkedRunner
	{
		if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
			self::markTestSkipped('Forking needs the pcntl and posix extensions.');
		}

		return new ForkedRunner(
			3,
			'auto',
			self::getContainer()->getByType(CpuCoreCounter::class), // @phpstan-ignore phpstanApi.classConstant
			$this->directory . '/workers',
			'test',
		);
	}

}
