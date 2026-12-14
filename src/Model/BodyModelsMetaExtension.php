<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Model;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

/**
 * Drops the whole result cache when a model is changed, added or removed, or the switch tracing the bodies in full
 * flips: either may change what any file's analysis read from a trace.
 *
 * @internal
 */
// @phpstan-ignore class.implementsDeprecatedInterface (a model is read by any trace, so no file names it)
final class BodyModelsMetaExtension implements ResultCacheMetaExtension
{

	private BodyModelRegistry $models;

	public function __construct(BodyModelRegistry $models)
	{
		$this->models = $models;
	}

	public function getKey(): string
	{
		return 'orisai.trace.bodyModels';
	}

	public function getHash(): string
	{
		return $this->models->digest();
	}

}
