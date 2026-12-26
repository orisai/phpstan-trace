<?php declare(strict_types = 1);

namespace OriPhpstan\Trace;

use OriPhpstan\Trace\Support\FileReplacement;

/**
 * The first-party code of every domain: the paths of the configuration, excludePaths inside them, never the paths one
 * run names on the command line.
 *
 * @internal
 */
final class ProjectPaths
{

	/** @var list<string> */
	private array $paths;

	private FileReplacement $replacement;

	/**
	 * @param list<string> $paths
	 */
	public function __construct(array $paths, ?FileReplacement $replacement = null)
	{
		$this->paths = $paths;
		$this->replacement = $replacement ?? new FileReplacement();
	}

	/**
	 * What a file is compared with: the copy of a first-party file PHPStan analyses instead of it is first-party too.
	 *
	 * @return list<string>
	 */
	public function firstParty(): array
	{
		$copy = $this->replacement->getCopy();

		return $copy !== null && VendorBoundary::ofPaths($this->paths)->isFirstParty(
			$this->replacement->toProject($copy),
		)
			? [...$this->paths, $copy]
			: $this->paths;
	}

	/**
	 * What a store is keyed by.
	 *
	 * @return list<string>
	 */
	public function configured(): array
	{
		return $this->paths;
	}

}
