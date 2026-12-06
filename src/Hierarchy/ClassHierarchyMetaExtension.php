<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use OriPhpstan\Trace\Support\PackageType;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

/**
 * Not a salt: the class hierarchy index of a closed project is built here, in the main process, before any file is
 * analysed or handed to a worker (ResultCacheManager::restore() calls every meta extension once, the only pre-analysis
 * seam). The hash never moves; what an analysis reads of the index is tracked per class (ClassHierarchyValueExtension).
 *
 * @internal
 */
// @phpstan-ignore class.implementsDeprecatedInterface (the only pre-analysis seam, see above)
final class ClassHierarchyMetaExtension implements ResultCacheMetaExtension
{

	private ClassHierarchy $hierarchy;

	private PackageType $packageType;

	public function __construct(ClassHierarchy $hierarchy, PackageType $packageType)
	{
		$this->hierarchy = $hierarchy;
		$this->packageType = $packageType;
	}

	public function getKey(): string
	{
		return 'orisai.trace.classHierarchy';
	}

	public function getHash(): string
	{
		if ($this->packageType->get() === PackageType::PROJECT) {
			$this->hierarchy->prepare();
		}

		return 'pre-analysis build';
	}

}
