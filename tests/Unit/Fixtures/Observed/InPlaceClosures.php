<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Observed;

use Closure;
use function array_map;
use function call_user_func;
use function register_shutdown_function;
use function uasort;

final class InPlaceClosures
{

	/** @var list<Closure> */
	private array $kept = [];

	public function toAFunction(): void
	{
		array_map(static function (): void {
			self::mark('ran');
		}, [1]);
	}

	public function named(): void
	{
		$items = [1];
		uasort(callback: static fn (): int => self::mark('ran'), array: $items);
	}

	public function toALaterFunction(): void
	{
		register_shutdown_function(static function (): void {
			self::mark('ran');
		});
	}

	public function toAnAnnotatedMethod(): void
	{
		$this->invoking(static function (): void {
			self::mark('ran');
		});
	}

	public function toAnAnnotatedStaticMethod(): void
	{
		self::invokingStatically(1, static function (): void {
			self::mark('ran');
		});
	}

	public function toAnAnnotatedConstructor(): void
	{
		new InvokingConstructor(static function (): void {
			self::mark('ran');
		});
	}

	public function toAMethod(): void
	{
		$this->unannotated(static function (): void {
			self::mark('ran');
		});
	}

	public function variadic(): void
	{
		invokingEach(static function (): void {
			self::mark('first');
		}, static function (): void {
			self::mark('second');
		});
	}

	public function toALaterFirstPartyFunction(): void
	{
		keepingCallback(static function (): void {
			self::mark('ran');
		});
	}

	public function invokedExpression(): void
	{
		(static function (): void {
			self::mark('ran');
		})();
	}

	public function calledLocal(): void
	{
		$run = static function (): void {
			self::mark('ran');
		};
		$run();
	}

	public function localToAFunction(): void
	{
		$run = static function (): void {
			self::mark('ran');
		};
		array_map($run, [1]);
	}

	public function firstClassCallableOfALocal(): void
	{
		$run = static function (): void {
			self::mark('ran');
		};
		array_map($run(...), [1]);
		$again = $run(...);
		$again();
	}

	public function userFunction(): void
	{
		call_user_func(static function (): void {
			self::mark('ran');
		});
	}

	public function nested(): void
	{
		array_map(static function (): void {
			(static function (): void {
				self::mark('ran');
			})();
		}, [1]);
	}

	public function calledInANestedClosure(): void
	{
		$run = static function (): void {
			self::mark('ran');
		};
		array_map(static function () use ($run): void {
			$run();
		}, [1]);
	}

	public function calledInAKeptClosure(): void
	{
		$run = static function (): void {
			self::mark('ran');
		};
		$this->unannotated(static function () use ($run): void {
			$run();
		});
	}

	public function returned(): Closure
	{
		return static function (): void {
			self::mark('ran');
		};
	}

	/**
	 * @param-immediately-invoked-callable $callback
	 */
	private function invoking(callable $callback): void
	{
		$callback();
	}

	/**
	 * @param-immediately-invoked-callable $callback
	 */
	private static function invokingStatically(int $times, callable $callback): void
	{
		$callback($times);
	}

	private function unannotated(Closure $callback): void
	{
		$this->kept[] = $callback;
		$callback();
	}

	private static function mark(string $name): int
	{
		return 0;
	}

}

final class InvokingConstructor
{

	/**
	 * @param-immediately-invoked-callable $callback
	 */
	public function __construct(callable $callback)
	{
		$callback();
	}

}

function invokingEach(callable ...$callbacks): void
{
	foreach ($callbacks as $callback) {
		$callback();
	}
}

/**
 * @param-later-invoked-callable $callback
 */
function keepingCallback(callable $callback): void
{
	register_shutdown_function($callback);
}
