<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;

/**
 * A property accessed by name, where a hook of the property or a magic method of its object, when it has one, runs:
 * a read (a get hook, `__get()`), a write with the value assigned (a set hook, `__set()`; no value for a compound
 * assignment, which reads the property first), the test of `isset()`, `empty()` and `??` (a get hook, `__isset()`), the
 * read of a property that test found set (`__get()` alone: a hook ran at the test) and an unset (`__unset()`).
 *
 * @internal
 */
final class PropertyAccess implements Node
{

	public const READ = 'read';

	public const WRITE = 'write';

	public const ISSET = 'isset';

	public const READ_SET = 'readSet';

	public const UNSET = 'unset';

	/** @var PropertyFetch|NullsafePropertyFetch */
	private $fetch;

	/** @var self::READ|self::WRITE|self::ISSET|self::READ_SET|self::UNSET */
	private string $kind;

	private ?Expr $value;

	/**
	 * @param PropertyFetch|NullsafePropertyFetch $fetch
	 * @param self::READ|self::WRITE|self::ISSET|self::READ_SET|self::UNSET $kind
	 */
	public function __construct($fetch, string $kind, ?Expr $value = null)
	{
		$this->fetch = $fetch;
		$this->kind = $kind;
		$this->value = $value;
	}

	/**
	 * @return PropertyFetch|NullsafePropertyFetch
	 */
	public function getFetch()
	{
		return $this->fetch;
	}

	/**
	 * @return self::READ|self::WRITE|self::ISSET|self::READ_SET|self::UNSET
	 */
	public function getKind(): string
	{
		return $this->kind;
	}

	public function isWrite(): bool
	{
		return $this->kind === self::WRITE;
	}

	public function getValue(): ?Expr
	{
		return $this->value;
	}

}
