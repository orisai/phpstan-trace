<?php declare(strict_types = 1);

namespace OriPhpstan\Trace;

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

	/**
	 * @param list<string> $paths
	 */
	public function __construct(array $paths)
	{
		$this->paths = $paths;
	}

	/**
	 * @return list<string>
	 */
	public function firstParty(): array
	{
		return $this->paths;
	}

}
