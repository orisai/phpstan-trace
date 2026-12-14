<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use function count;
use function max;

// A foreach whose body runs once per item of the iterated array, one after another: the body leaves early nowhere and
// writes no variable the loop assigns. The items are those of the array literal written in the loop's head, or, for
// any other iterated expression, those the hooks know (TraceHooks::iteratedItems()).

/**
 * @internal
 */
final class Unrolling
{

	// The most items an array is unrolled over, and the most arrays a loop's hooks may know it to be.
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

	// The variables the loop assigns.

	/**
	 * @return list<string>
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

	// The loop's body as written.

	/**
	 * @return array<Stmt>
	 */
	public function getStatements(): array
	{
		return $this->statements;
	}

	// Each variable the loop assigns an item's value to, with the keys a destructuring takes it at, outermost first
	// (none for a plain value variable).

	/**
	 * @return list<array{string, list<int|string>}>
	 */
	public function getValues(): array
	{
		return $this->values;
	}

	public function getKey(): ?string
	{
		return $this->key;
	}

	// The items of the literal in the loop's head, null where the hooks are asked.

	/**
	 * @return list<array{Int_|String_, Expr}>|null
	 */
	public function getItems(): ?array
	{
		return $this->items;
	}

	public function getIterated(): Expr
	{
		return $this->iterated;
	}

	// A plain value variable, no destructuring.
	public function isPlain(): bool
	{
		return count($this->values) === 1 && $this->values[0][1] === [];
	}

	// The items of an array literal as PHP builds the array: a key written again keeps its place and takes the later
	// value, a numeric string key is an integer, an item without a key takes the next integer. Null where a key is not
	// a literal string or a non-negative integer, or an item is unpacked or by reference.

	/**
	 * @return list<array{Int_|String_, Expr}>|null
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

	// Items a key is given to again keep the place of the first and take the later value; numeric string keys are the
	// integers PHP makes of them. Null where a key is negative: the next integer key PHP gives after it depends on the
	// PHP version.

	/**
	 * @template T of Expr|null
	 * @param list<array{Int_|String_, T}> $items
	 * @return list<array{Int_|String_, T}>|null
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

	// What a destructuring takes from an item's value at the keys, null where the value is unknown or no array literal
	// holding them.

	/**
	 * @param list<int|string> $path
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
