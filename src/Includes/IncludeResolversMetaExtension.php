<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Includes;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

/**
 * Drops the whole result cache when a resolver is changed, added or removed: it may change what any trace exposes at an
 * include.
 *
 * @internal
 */
// @phpstan-ignore class.implementsDeprecatedInterface (an include site is read by any trace, so no file names it)
final class IncludeResolversMetaExtension implements ResultCacheMetaExtension
{

	private IncludeResolvers $resolvers;

	public function __construct(IncludeResolvers $resolvers)
	{
		$this->resolvers = $resolvers;
	}

	public function getKey(): string
	{
		return 'orisai.trace.includeResolvers';
	}

	public function getHash(): string
	{
		return $this->resolvers->digest();
	}

}
