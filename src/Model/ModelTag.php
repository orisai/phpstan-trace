<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Model;

use OriPhpstan\Trace\Support\WrittenTags;

/**
 * `@orisai-trace-model-overrides` on the method of a body model: the model runs for an overriding method too.
 */
final class ModelTag
{

	public const Prefix = '@orisai-trace-';

	public const Overrides = '@orisai-trace-model-overrides';

	public static function isWrittenIn(?string $docComment): bool
	{
		foreach ($docComment === null ? [] : WrittenTags::ofText($docComment, self::Overrides) as [$name]) {
			if ($name === self::Overrides) {
				return true;
			}
		}

		return false;
	}

}
