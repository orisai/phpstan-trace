<?php declare(strict_types = 1);

// Scratch instrumentation of the general-semantics study (not part of any library): counts library syntax walks over
// PHP nodes and the core's body walks; GSX_OUT receives JSON at shutdown.

spl_autoload_register(static function (string $class): void {
	if (in_array($class, ['GsxNodeFinder', 'GsxNodeTraverser', 'GsxCountingVisitor'], true)) {
		require __DIR__ . '/' . $class . '.php';
	}
});

final class Gsx
{

	/** The caller a BodyNodes::find() walk is attributed to while it runs. */
	public static string $cur = '?';

	/** @var array<string, int> */
	public static array $calls = [];

	/** @var array<string, int> */
	public static array $nodes = [];

	/** @var array<string, array<string, array{int, int, int}>> domain => body => [walks, paths, nodes] */
	public static array $bodies = [];

	/** @var array<string, int> */
	public static array $built = [];

	/** @var array<int, int> */
	private static array $sizes = [];

	public static function call(string $what, int $n = 1): void
	{
		self::$calls[$what] = (self::$calls[$what] ?? 0) + $n;
	}

	public static function walk(string $what, int $nodes = 1): void
	{
		self::$nodes[$what] = (self::$nodes[$what] ?? 0) + $nodes;
	}

	public static function caller(array $skip): string
	{
		foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $index => $frame) {
			if ($index === 0) {
				continue;
			}

			$class = $frame['class'] ?? '';
			if ($class === 'Gsx' || in_array($class, $skip, true)) {
				continue;
			}

			$function = preg_replace('~^\{closure:(.*?)(\(\))?:\d+\}$~', '$1', $frame['function']);
			if (strpos($function, '::') === false && $class !== '') {
				$function = $class . '::' . $function;
			}

			return preg_replace('~^OriPhpstan\\\\~', '', $function);
		}

		return '?';
	}

	/**
	 * @param PhpParser\Node|array<PhpParser\Node> $nodes
	 */
	public static function size($nodes): int
	{
		if (is_array($nodes)) {
			$n = 0;
			foreach ($nodes as $node) {
				if ($node instanceof PhpParser\Node) {
					$n += self::size($node);
				}
			}

			return $n;
		}

		$id = spl_object_id($nodes);
		if (isset(self::$sizes[$id])) {
			return self::$sizes[$id];
		}

		$n = 1;
		foreach ($nodes->getSubNodeNames() as $name) {
			$sub = $nodes->$name;
			if ($sub instanceof PhpParser\Node) {
				$n += self::size($sub);
			} elseif (is_array($sub)) {
				$n += self::size($sub);
			}
		}

		return self::$sizes[$id] = $n;
	}

	public static function body(object $hooks, object $frame, int $paths): void
	{
		$node = $frame->getNode();
		$domain = preg_replace('~^.*\\\\~', '', get_class($hooks));
		$key = $frame->getFile() . ':' . $node->getStartLine() . ':' . $frame->getMethodName();
		$entry = self::$bodies[$domain][$key] ?? [0, 0, 0];
		$entry[0]++;
		$entry[1] += $paths;
		$entry[2] = self::size($node);
		self::$bodies[$domain][$key] = $entry;
	}

	public static function built(object $node): void
	{
		$key = get_class($node) . ':' . $node->getStartLine() . ':' . ($node->name ?? '{closure}');
		self::$built[$key] = (self::$built[$key] ?? 0) + 1;
	}

	public static function dump(): void
	{
		$out = getenv('GSX_OUT');
		if ($out === false || $out === '') {
			return;
		}

		file_put_contents($out . '.' . getmypid() . '.json', json_encode([
			'calls' => self::$calls,
			'nodes' => self::$nodes,
			'bodies' => self::$bodies,
			'built' => self::$built,
		]));
	}

}

register_shutdown_function([Gsx::class, 'dump']);
