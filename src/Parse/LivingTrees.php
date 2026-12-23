<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Parse;

use PhpParser\Node\Stmt;
use WeakReference;
use function array_key_first;
use function clearstatcache;
use function filemtime;
use function filesize;
use function is_file;
use function spl_object_id;

/**
 * The parsed files something in the process still holds, so a file has one tree at a time; it holds none itself.
 */
final class LivingTrees
{

	/** @var array<string, array{array{int|false, int|false}, list<WeakReference<Stmt>>}> */
	private array $trees = [];

	/** @var array<int, array{WeakReference<Stmt>, string}> */
	private array $owners = [];

	/**
	 * @return list<Stmt>|null null where a statement of the tree was freed or the file changed since
	 */
	public function find(string $file): ?array
	{
		if (!isset($this->trees[$file])) {
			return null;
		}

		[$version, $references] = $this->trees[$file];
		$stmts = [];
		foreach ($references as $reference) {
			$stmt = $reference->get();
			if ($stmt === null) {
				unset($this->trees[$file]);

				return null;
			}

			$stmts[] = $stmt;
		}

		if ($version !== self::version($file)) {
			unset($this->trees[$file]);

			return null;
		}

		return $stmts;
	}

	/**
	 * @param array<Stmt> $stmts
	 * @return bool false where the tree is another file's: PHPStan's AST cache keys a tree by its source
	 */
	public function add(string $file, array $stmts): bool
	{
		$first = $stmts[array_key_first($stmts) ?? 0] ?? null;
		if ($first === null) {
			return true;
		}

		$id = spl_object_id($first);
		if (isset($this->owners[$id]) && $this->owners[$id][0]->get() === $first) {
			if ($this->owners[$id][1] !== $file) {
				return false;
			}
		} else {
			$this->owners[$id] = [WeakReference::create($first), $file];
		}

		$references = [];
		foreach ($stmts as $stmt) {
			$references[] = WeakReference::create($stmt);
		}

		$this->trees[$file] = [self::version($file), $references];

		return true;
	}

	/**
	 * @return array{int|false, int|false}
	 */
	private static function version(string $file): array
	{
		clearstatcache(true, $file);

		return is_file($file) ? [filemtime($file), filesize($file)] : [false, false];
	}

}
