<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Model;

use OriPhpstan\Trace\Support\PackageTag;
use OriPhpstan\Trace\Support\TagDefinition;
use OriPhpstan\Trace\Support\TagRegistry;
use OriPhpstan\Trace\Support\WrittenTags;

/**
 * `@orisai-trace-model-overrides` on the method of a body model: the model runs for an overriding method too.
 */
final class ModelTag
{

	private const Prefix = '@orisai-trace-';

	public const Overrides = '@orisai-trace-model-overrides';

	public static function definition(): PackageTag
	{
		return new TagDefinition(
			self::Overrides,
			PackageTag::OnMethod,
			PackageTag::NotInherited,
			'it is read on a method of a body model',
			'orisai.trace',
			false,
			true,
			false,
		);
	}

	public static function registry(): TagRegistry
	{
		return new TagRegistry(self::Prefix, 'orisai.trace', [self::definition()]);
	}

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
