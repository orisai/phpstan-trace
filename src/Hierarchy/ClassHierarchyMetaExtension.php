<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

// Not a salt: the class hierarchy index is built here, in every project type, in the main process, before any file is
// analysed or handed to a worker (ResultCacheManager::restore() calls every meta extension once, the only pre-analysis
// seam). The hash never moves; what an analysis reads of the index is tracked per class (ClassHierarchyValueExtension).
/**
 * @internal
 */
// @phpstan-ignore class.implementsDeprecatedInterface (the only pre-analysis seam, see above)
final class ClassHierarchyMetaExtension implements ResultCacheMetaExtension
{

	private ClassHierarchy $hierarchy;

	public function __construct(ClassHierarchy $hierarchy)
	{
		$this->hierarchy = $hierarchy;
	}

	public function getKey(): string
	{
		return 'orisai.trace.classHierarchy';
	}

	public function getHash(): string
	{
		$this->hierarchy->prepare();

		return 'pre-analysis build';
	}

}
