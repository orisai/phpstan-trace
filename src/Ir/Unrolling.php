<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use function count;
use function max;

/**
 * A foreach whose body runs once per item of the iterated array, from a literal in its head or the hooks' items.
 *
 * @internal
 */
final class Unrolling
{

	/** The most items an array is unrolled over, and the most arrays the hooks may answer. */
	public const MAX_ITEMS = 8;

	/** @var list<array{string, list<int|string>}> */
	private array $values;

	private ?string $key;

	/** @var list<array{Int_|String_, Expr}>|null */
	private ?array $items;

	private Expr $iterated;

	/** @var array<Stmt> */
	private array $statements;

	/**
	 * @param list<array{string, list<int|string>}> $values
	 * @param list<array{Int_|String_, Expr}>|null $items
	 * @param array<Stmt> $statements
	 */
	public function __construct(array $values, ?string $key, ?array $items, Expr $iterated, array $statements)
	{
		$this->values = $values;
		$this->key = $key;
		$this->items = $items;
		$this->iterated = $iterated;
		$this->statements = $statements;
	}

	/**
	 * @return list<string> the variables the loop assigns
	 */
	public function getNames(): array
	{
		$names = [];
		foreach ($this->values as [$name]) {
			$names[] = $name;
		}

		if ($this->key !== null) {
			$names[] = $this->key;
		}

		return $names;
	}

	/**
	 * @return array<Stmt> the loop's body as written
	 */
	public function getStatements(): array
	{
		return $this->statements;
	}

	/**
	 * @return list<array{string, list<int|string>}> each value variable with the destructuring keys leading to it
	 */
	public function getValues(): array
	{
		return $this->values;
	}

	public function getKey(): ?string
	{
		return $this->key;
	}

	/**
	 * @return list<array{Int_|String_, Expr}>|null the literal's items, null where the hooks are asked
	 */
	public function getItems(): ?array
	{
		return $this->items;
	}

	public function getIterated(): Expr
	{
		return $this->iterated;
	}

	/**
	 * Whether the value variable is plain, not destructured.
	 */
	public function isPlain(): bool
	{
		return count($this->values) === 1 && $this->values[0][1] === [];
	}

	/**
	 * The items of an array literal as PHP builds the array.
	 *
	 * @return list<array{Int_|String_, Expr}>|null null for a computed or negative key, an unpacked or by-reference item
	 */
	public static function literalItems(Array_ $literal): ?array
	{
		$items = [];
		$next = 0;
		foreach ($literal->items as $item) {
			if ($item->unpack || $item->byRef) {
				return null;
			}

			if ($item->key === null) {
				$key = new Int_($next);
			} elseif ($item->key instanceof Int_ || $item->key instanceof String_) {
				$key = $item->key;
			} else {
				return null;
			}

			$items[] = [$key, $item->value];
			$next = $key instanceof Int_ ? max($next, $key->value + 1) : $next;
		}

		return self::deduplicated($items);
	}

	/**
	 * The items with a repeated key merged into the first place with the later value, numeric string keys as integers.
	 *
	 * @template T of Expr|null
	 * @param list<array{Int_|String_, T}> $items
	 * @return list<array{Int_|String_, T}>|null null for a negative key, after which PHP versions number differently
	 */
	public static function deduplicated(array $items): ?array
	{
		$deduplicated = [];
		$positions = [];
		foreach ($items as [$key, $value]) {
			if ($key instanceof String_ && (string) (int) $key->value === $key->value) {
				$key = new Int_((int) $key->value, $key->getAttributes());
			}

			if ($key instanceof Int_ && $key->value < 0) {
				return null;
			}

			$at = ($key instanceof Int_ ? 'i' : 's') . $key->value;
			if (isset($positions[$at])) {
				$deduplicated[$positions[$at]] = [$deduplicated[$positions[$at]][0], $value];
			} else {
				$positions[$at] = count($deduplicated);
				$deduplicated[] = [$key, $value];
			}
		}

		return $deduplicated;
	}

	/**
	 * What a destructuring takes from an item's value at the keys.
	 *
	 * @param list<int|string> $path
	 * @return Expr|null null where the value is unknown or no array literal holding them
	 */
	public static function element(?Expr $value, array $path): ?Expr
	{
		foreach ($path as $step) {
			$items = $value instanceof Array_ ? self::literalItems($value) : null;
			if ($items === null) {
				return null;
			}

			$found = null;
			foreach ($items as [$key, $item]) {
				if ($key->value === $step) {
					$found = $item;
				}
			}

			if ($found === null) {
				return null;
			}

			$value = $found;
		}

		return $value;
	}

}
