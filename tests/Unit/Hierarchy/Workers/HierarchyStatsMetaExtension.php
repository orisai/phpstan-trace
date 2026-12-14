<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Workers;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use function file_put_contents;
use function getenv;
use function getmypid;
use function json_encode;

/**
 * Logs what the main process's class hierarchy was read from and the snapshot it names to the workers.
 */
// @phpstan-ignore class.implementsDeprecatedInterface (the only pre-analysis seam, as ClassHierarchyMetaExtension)
final class HierarchyStatsMetaExtension implements ResultCacheMetaExtension
{

	private ClassHierarchy $hierarchy;

	private string $log;

	public function __construct(ClassHierarchy $hierarchy, string $log)
	{
		$this->hierarchy = $hierarchy;
		$this->log = $log;
	}

	public function getKey(): string
	{
		return 'orisai-trace-hierarchy-stats';
	}

	public function getHash(): string
	{
		$this->hierarchy->prepare();
		file_put_contents($this->log, json_encode([
			'pid' => getmypid(),
			'stats' => $this->hierarchy->stats(),
			'reference' => $this->hierarchy->reference(),
			'scanDirectories' => getenv('PHP_INI_SCAN_DIR'),
		]));

		return '';
	}

}
