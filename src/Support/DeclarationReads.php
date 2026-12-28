<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Node\Name\FullyQualified;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ReflectionProvider;
use function array_keys;
use function array_pop;
use function strncmp;

/**
 * The files declarations read a value of: `const A = Foo::B` rests on the file of Foo, which PHPStan reads once per
 * process (docs/internals/declaration-dependencies.md#what-is-outside-the-file).
 */
final class DeclarationReads
{

	private ReflectionProvider $reflectionProvider;

	private FileNames $names;

	private InstalledPackages $packages;

	private ?UnrecordedFinds $finds;

	/** @var array<string, array<string, true>> */
	private array $ofFile = [];

	public function __construct(
		ReflectionProvider $reflectionProvider,
		Parser $parser,
		InstalledPackages $packages,
		?UnrecordedFinds $finds = null,
		?FileNames $names = null
	)
	{
		$this->names = $names ?? new FileNames($parser, new FileHashes());
		$this->finds = $finds;
		$this->packages = $packages;
		$this->reflectionProvider = $reflectionProvider;
	}

	/**
	 * @param list<string> $files those of an installed package read others of installed packages only
	 * @return list<string> the files read by the declarations of those, further ones they read included
	 */
	public function filesOf(array $files): array
	{
		$read = [];
		while ($files !== []) {
			$file = array_pop($files);
			foreach ($this->ofFile[$file] ??= $this->readBy($file) as $other => $_) {
				if (!isset($read[$other])) {
					$read[$other] = true;
					$files[] = $other;
				}
			}
		}

		return array_keys($read);
	}

	/**
	 * @return array<string, true>
	 */
	private function readBy(string $file): array
	{
		if ($this->packages->packageOf($file) !== null) {
			return [];
		}

		$named = $this->names->inDeclarationsOf($file);

		return $this->finds === null
			? $this->declaring($named, $file)
			: $this->finds->during(fn (): array => $this->declaring($named, $file));
	}

	/**
	 * @param array<string, bool> $named
	 * @return array<string, true>
	 */
	private function declaring(array $named, string $file): array
	{
		$files = [];
		foreach ($named as $symbol => $isRead) {
			$declaring = $isRead ? $this->declaringFile($symbol) : null;
			// PHPStan's stubs of the symbols PHP has are in its phar.
			if ($declaring !== null && $declaring !== $file && strncmp($declaring, 'phar://', 7) !== 0) {
				$files[$declaring] = true;
			}
		}

		return $files;
	}

	private function declaringFile(string $symbol): ?string
	{
		[$kind, $name] = NamedSymbols::split($symbol);
		if ($kind === NamedSymbols::Class_) {
			return $this->reflectionProvider->hasClass($name)
				? $this->reflectionProvider->getClass($name)->getFileName()
				: null;
		}

		$constant = new FullyQualified($name);

		return $kind === NamedSymbols::Constant && $this->reflectionProvider->hasConstant($constant, null)
			? $this->reflectionProvider->getConstant($constant, null)->getFileName()
			: null;
	}

}
