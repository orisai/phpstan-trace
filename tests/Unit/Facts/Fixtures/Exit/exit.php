<?php declare(strict_types = 1);

// Prints what runs around an exit inside a try: never a catch (even of Throwable), never a finally; the shutdown
// functions run.

function stopHere(): void
{
	exit(0);
}

register_shutdown_function(static function (): void {
	echo "shutdown\n";
});

$how = $argv[1] ?? 'exit';
try {
	try {
		echo "try\n";
		if ($how === 'exit') {
			exit(0);
		} elseif ($how === 'die') {
			die();
		} elseif ($how === 'call') {
			stopHere();
		} else {
			(static function (): void {
				exit(0);
			})();
		}

		echo "after\n";
	} catch (Throwable $e) {
		echo "caught\n";
	} finally {
		echo "finally\n";
	}
} finally {
	echo "outer finally\n";
}
