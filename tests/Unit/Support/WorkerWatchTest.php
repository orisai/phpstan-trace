<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\WorkerWatch;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function count;

final class WorkerWatchTest extends BaseTestCase
{

	private string $directory;

	private int $now = 0;

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = TempDirectory::path('worker-watch');
		FileSystem::createDir($this->directory);
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
		parent::tearDown();
	}

	public function testTheTimeOfAWorkerStartsAgainWithEachOfItsJobs(): void
	{
		$watch = $this->watch(3.0);
		WorkerWatch::report($this->file(1), 0);

		// Ten jobs of two seconds each, under a timeout of three.
		$timedOut = $watch->wait([1 => $this->file(1)], function (): bool {
			if ($this->now % 2 === 0) {
				WorkerWatch::report($this->file(1), $this->now);
			}

			return $this->now === 20;
		});

		self::assertNull($timedOut);
		self::assertSame(20, $this->now);
	}

	public function testAWorkerStuckInAJobTimesOutWhileOthersGoOn(): void
	{
		$watch = $this->watch(3.0);
		$asked = [];

		$timedOut = $watch->wait(
			[1 => $this->file(1), 2 => $this->file(2), 3 => $this->file(3)],
			function (int $worker) use (&$asked): bool {
				$asked[$worker] = ($asked[$worker] ?? 0) + 1;
				if ($worker === 1) {
					WorkerWatch::report($this->file(1), $this->now);
				}

				if ($worker === 2 && $this->now < 5) {
					WorkerWatch::report($this->file(2), 40 + $this->now);
				}

				return $worker === 3 && $this->now === 1;
			},
		);

		self::assertSame(2, $timedOut);
		self::assertSame(44, WorkerWatch::reported($this->file(2)));
		self::assertSame(8, $this->now, 'the last job was seen at 4, more than three seconds later is 8');
		self::assertSame(2, $asked[3], 'a worker that ended is not asked again');
	}

	public function testAWorkerThatReportedNothingTimesOutToo(): void
	{
		self::assertSame(1, $this->watch(3.0)->wait([1 => $this->file(1)], static fn (): bool => false));
		self::assertNull(WorkerWatch::reported($this->file(1)));
	}

	public function testWithoutATimeoutTheWorkersAreWaitedFor(): void
	{
		self::assertNull($this->watch(null)->wait([1 => $this->file(1)], fn (): bool => $this->now === 100_000));
		self::assertSame(100_000, $this->now);
	}

	public function testTheRealClockTellsTheTime(): void
	{
		$asked = [];

		self::assertSame(1, (new WorkerWatch(0.05))->wait(
			[1 => $this->file(1)],
			static function (int $worker) use (&$asked): bool {
				$asked[] = $worker;

				return false;
			},
		));
		self::assertGreaterThan(1, count($asked));
	}

	private function watch(?float $timeout): WorkerWatch
	{
		return new WorkerWatch(
			$timeout,
			fn (): int => $this->now * 1_000_000_000,
			function (): void {
				$this->now++;
			},
		);
	}

	private function file(int $worker): string
	{
		return $this->directory . '/' . $worker . '.progress';
	}

}
