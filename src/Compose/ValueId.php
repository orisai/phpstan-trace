<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use function explode;
use function spl_object_id;
use function strlen;
use function strncmp;
use function substr;

/**
 * The objects a value may be, by abstract identity: the traced object, an object created where a traced value is handed
 * to its constructor, a callable created where it is written, or an object a domain names without the core's prefix.
 */
final class ValueId
{

	public const ENTRY = '@this';

	private const ALLOCATION_PREFIX = '@new:';

	private const CALLABLE_PREFIX = '@fn:';

	private const CALLED_BACK = '<';

	/**
	 * An object the trace has no identity for, held where a local or a return may be one: a join with a path holding a
	 * known object keeps that it may be another one.
	 */
	public const UNKNOWN = '@unknown';

	public const THIS = "\0this";

	public const RETURNED = "\0return";

	/**
	 * The calls out of a creating body that tell its objects apart: an object a body creates is another one for each call
	 * site the body is entered from, up to this many calls out.
	 */
	public const CONTEXT_DEPTH = 3;

	public static function allocation(
		string $class,
		string $file,
		int $position,
		bool $calledBack = false,
		?Frame $frame = null
	): string
	{
		return self::ALLOCATION_PREFIX . $class . '@' . $file . ':' . $position . ($calledBack ? self::CALLED_BACK : '')
			. ($frame === null ? '' : $frame->allocationContext(self::CONTEXT_DEPTH));
	}

	/** The class an allocation creates. */
	public static function allocatedClass(string $id): string
	{
		return explode('@', substr($id, strlen(self::ALLOCATION_PREFIX)), 2)[0];
	}

	public static function isAllocation(string $id): bool
	{
		return strncmp($id, self::ALLOCATION_PREFIX, strlen(self::ALLOCATION_PREFIX)) === 0;
	}

	/**
	 * A callable created where it is written - a closure, a first-class callable, a callable array - holding what it
	 * captures and the object it is bound to as its fields.
	 */
	public static function callable(string $file, int $position): string
	{
		return self::CALLABLE_PREFIX . $file . ':' . $position;
	}

	public static function isCallable(string $id): bool
	{
		return strncmp($id, self::CALLABLE_PREFIX, strlen(self::CALLABLE_PREFIX)) === 0;
	}

	/** Whether the trace keeps the object's fields: an allocation or a callable. */
	public static function isHolder(string $id): bool
	{
		return self::isAllocation($id) || self::isCallable($id);
	}

	/** Whether the object is the core's rather than a domain's. */
	public static function isCore(string $id): bool
	{
		return strncmp($id, '@', 1) === 0;
	}

	public static function result(object $call): string
	{
		return "\0call:" . spl_object_id($call);
	}

}
