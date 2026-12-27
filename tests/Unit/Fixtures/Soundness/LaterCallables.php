<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use Closure;

/** What a callable captures by reference is created after the statement handing the callable over. */
final class LaterCallables
{

	/** @var mixed */
	public static $kept;

	/** @var mixed */
	public $own;

	/** @var list<callable> */
	public array $onChange = [];

	public function handedToAnInternalFunction(): void
	{
		$traced = null;
		register_shutdown_function(static function () use (&$traced): void {
			mark('later', $traced);
		});
		$traced = new Traced();
	}

	public function handedToAnUnknownMethod(object $unknown): void
	{
		$traced = null;
		$unknown->later(static function () use (&$traced): void {
			mark('later', $traced);
		});
		$traced = new Traced();
	}

	public function heldInALocal(object $unknown): void
	{
		$traced = null;
		$callback = static function () use (&$traced): void {
			mark('later', $traced);
		};
		$unknown->later($callback);
		$traced = new Traced();
	}

	public function handedToAMethodThatStoresIt(): void
	{
		$traced = null;
		$this->store(static function () use (&$traced): void {
			mark('later', $traced);
		});
		$traced = new Traced();
	}

	public function stored(): void
	{
		$traced = null;
		self::$kept = static function () use (&$traced): void {
			mark('later', $traced);
		};
		$traced = new Traced();
	}

	public function storedInAnOwnProperty(): void
	{
		$traced = null;
		$this->own = static function () use (&$traced): void {
			mark('later', $traced);
		};
		$traced = new Traced();
	}

	public function storedInAnElement(): void
	{
		$traced = null;
		$this->own['key'][] = static function () use (&$traced): void {
			mark('later', $traced);
		};
		$traced = new Traced();
	}

	public function handedOnAPathThatThrows(object $unknown): void
	{
		$traced = null;
		$unknown->later(static function () use (&$traced): void {
			mark('later', $traced);
		});
		$traced = new Traced();

		throw new First();
	}

	public function handedOnSomePaths(object $unknown, bool $some): void
	{
		$traced = null;
		if ($some) {
			$unknown->later(static function () use (&$traced): void {
				mark('later', $traced);
			});
		}

		$traced = new Traced();
	}

	public function eachMayRunAfterTheOther(object $unknown): void
	{
		$first = null;
		$second = null;
		$unknown->later(static function () use (&$first): void {
			mark('first', $first);
		});
		$unknown->later(static function () use (&$first, &$second): void {
			$first = $second;
		});
		$second = new Traced();
	}

	public function aReadAfterTheHandOver(object $unknown): void
	{
		$traced = null;
		$unknown->later(static function () use (&$traced): void {
			$traced = new Traced();
		});
		mark('read', $traced);
	}

	public function oneThatExits(object $unknown): void
	{
		$traced = null;
		$unknown->later(static function () use (&$traced): void {
			mark('later', $traced);
			exit;
		});
		$traced = new Traced();
	}

	public function anEventsHandler(): void
	{
		$traced = null;
		$this->onChange[] = static function () use (&$traced): void {
			mark('later', $traced);
		};
		$traced = new Traced();
	}

	public function handedToAFunctionInvokingIt(): void
	{
		$traced = null;
		array_map(static function () use (&$traced): void {
			mark('immediately', $traced);
		}, [1]);
		$traced = new Traced();
	}

	public function handedToAMethodInvokingIt(): void
	{
		$traced = null;
		self::invokes(static function () use (&$traced): void {
			mark('immediately', $traced);
		});
		$traced = new Traced();
	}

	public function handedToAMethodOfAHeldObjectInvokingIt(): void
	{
		$traced = null;
		$holder = new EventHolder();
		$holder->invokes(static function () use (&$traced): void {
			mark('immediately', $traced);
		});
		$traced = new Traced();
	}

	public function handedToAMethodOfAHeldObjectKeepingIt(): void
	{
		$traced = null;
		$holder = new EventHolder();
		$holder->keeps(static function () use (&$traced): void {
			mark('later', $traced);
		});
		$traced = new Traced();
	}

	public function reboundToAnotherObject(object $other): void
	{
		$traced = null;
		self::$kept = Closure::bind(static function () use (&$traced): void {
			mark('rebound', $traced);
		}, $other);
		$traced = new Traced();
	}

	public static function invokes(callable $callback): void
	{
		$callback();
	}

	private function store(callable $callback): void
	{
		$this->own = $callback;
	}

}
