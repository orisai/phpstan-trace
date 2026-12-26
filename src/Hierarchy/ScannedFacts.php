<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use OriPhpstan\Trace\Support\ForkedRunner;
use OriPhpstan\Trace\Support\TokenFactsStore;
use function array_chunk;
use function array_keys;
use function array_map;
use function count;
use function file_get_contents;
use function sha1;
use function token_get_all;

/**
 * Reads the scanned files the hierarchy facts lack before the index asks for them, each tokenised once for both stores
 * of token facts, in forked workers where there are enough files.
 *
 * @phpstan-import-type Entry from HierarchyFactsStore
 * @phpstan-import-type Entry from TokenFactsStore as TokenEntry
 *
 * @internal
 */
final class ScannedFacts
{

	private const FILES_PER_JOB = 32;

	private const JOBS_PER_WORKER = 2;

	private HierarchyFactsStore $hierarchy;

	private TokenFactsStore $tokens;

	private ForkedRunner $runner;

	/** @var int<1, max> */
	private int $filesPerJob;

	/**
	 * @param int<1, max> $filesPerJob
	 */
	public function __construct(
		HierarchyFactsStore $hierarchy,
		TokenFactsStore $tokens,
		ForkedRunner $runner,
		int $filesPerJob = self::FILES_PER_JOB
	)
	{
		$this->hierarchy = $hierarchy;
		$this->tokens = $tokens;
		$this->runner = $runner;
		$this->filesPerJob = $filesPerJob;
	}

	/**
	 * @param list<string> $files
	 */
	public function read(array $files): void
	{
		$missing = [];
		foreach ($files as $file) {
			if (!$this->hierarchy->holds($file)) {
				$missing[] = $file;
			}
		}

		if ($missing === []) {
			return;
		}

		// Read before the fork, which hands it to every worker.
		foreach ($missing as $file) {
			$this->tokens->holds($file);
		}

		$jobs = array_chunk($missing, $this->filesPerJob);
		$names = array_map(static fn (int $index): string => (string) $index, array_keys($jobs));
		$results = $this->runner->run(
			$names,
			fn (string $job): array => $this->factsOf($jobs[(int) $job]),
			$this->runner->workersFor(count($jobs), self::JOBS_PER_WORKER),
		);
		foreach ($results as $facts) {
			foreach ($facts as [$file, $hierarchy, $tokens]) {
				$this->hierarchy->keep($file, $hierarchy);
				if ($tokens !== null) {
					$this->tokens->keep($file, $tokens);
				}
			}
		}

		$this->tokens->flush();
	}

	/**
	 * @param list<string> $files
	 * @return list<array{string, Entry, TokenEntry|null}>
	 */
	private function factsOf(array $files): array
	{
		$facts = [];
		foreach ($files as $file) {
			$source = @file_get_contents($file);
			if ($source === false) {
				continue; // @codeCoverageIgnore IO: a listed file vanished or cannot be read
			}

			$hash = sha1($source);
			// Silenced: a file written for a newer PHP than the one running the analysis must not print tokeniser notices.
			$tokens = @token_get_all($source);
			$facts[] = [
				$file,
				HierarchyFactsStore::entryOf($hash, $tokens),
				$this->tokens->holds($file) ? null : TokenFactsStore::entryOf($hash, $tokens),
			];
		}

		return $facts;
	}

}
