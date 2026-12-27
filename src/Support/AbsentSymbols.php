<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Node\Name\FullyQualified;
use PHPStan\Analyser\ResultCache\ClassResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\ConstantResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\FunctionResultCacheValueExtension;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use PHPStan\Reflection\ReflectionProvider;
use function array_keys;
use function array_map;
use function strncmp;

/**
 * The symbols code names that do not exist, absent ancestors of its classes included, as values of PHPStan's result cache:
 * an answer read from the code holds until one exists (docs/internals/declaration-dependencies.md#what-is-outside-the-file).
 */
final class AbsentSymbols
{

	private ReflectionProvider $reflectionProvider;

	private Parser $parser;

	private InstalledPackages $packages;

	/** @var array<string, array<string, array{class-string, string, string}>> */
	private array $ofFile = [];

	/** @var array<string, array<string, array{class-string, string, string}>> */
	private array $ofDeclarations = [];

	/** @var array<string, array<string, array{class-string, string, string}>> */
	private array $ofAncestors = [];

	public function __construct(ReflectionProvider $reflectionProvider, Parser $parser, InstalledPackages $packages)
	{
		$this->packages = $packages;
		$this->reflectionProvider = $reflectionProvider;
		$this->parser = $parser;
	}

	/**
	 * @param list<string> $files those of an installed package change with it only
	 * @return array<string, array{class-string, string, string}> the extension class, the key and the value of an absent symbol, by symbol
	 */
	public function namedIn(array $files): array
	{
		$absent = [];
		foreach ($files as $file) {
			$absent += $this->ofFile[$file] ??= $this->absentIn($file, true);
		}

		return $absent;
	}

	/**
	 * For an answer that read no body of the files.
	 *
	 * @param list<string> $files those of an installed package change with it only
	 * @return array<string, array{class-string, string, string}> as namedIn()
	 */
	public function namedInDeclarationsOf(array $files): array
	{
		$absent = [];
		foreach ($files as $file) {
			$absent += $this->ofDeclarations[$file] ??= $this->absentIn($file, false);
		}

		return $absent;
	}

	/**
	 * @param list<string> $symbols as NamedSymbols names them
	 * @return array<string, array{class-string, string, string}> the extension class, the key and the value of an absent symbol, by symbol
	 */
	public function among(array $symbols): array
	{
		$absent = [];
		foreach ($symbols as $symbol) {
			if (!$this->isPresent($symbol)) {
				$absent[$symbol] = self::dependencyOn($symbol);

				continue;
			}

			[$kind, $name] = NamedSymbols::split($symbol);
			if ($kind === NamedSymbols::Class_) {
				$absent += $this->ofAncestors[$name] ??= $this->absentAncestorsOf($name);
			}
		}

		return $absent;
	}

	/**
	 * @return array<string, array{class-string, string, string}>
	 */
	private function absentAncestorsOf(string $className): array
	{
		$native = $this->reflectionProvider->getClass($className)->getNativeReflection()->getBetterReflection();
		$ancestors = [...$native->getInterfaceClassNames(), ...$native->getTraitClassNames()];
		$parent = $native->getParentClassName();
		if ($parent !== null) {
			$ancestors[] = $parent;
		}

		// Guards against a class extending itself through others.
		$this->ofAncestors[$className] = [];

		return $this->among(array_map(
			static fn (string $name): string => NamedSymbols::Class_ . ' ' . $name,
			$ancestors,
		));
	}

	public function isPresent(string $symbol): bool
	{
		[$kind, $name] = NamedSymbols::split($symbol);
		if ($name === '') {
			return false;
		}

		if ($kind === NamedSymbols::Class_) {
			return $this->reflectionProvider->hasClass($name);
		}

		return $kind === NamedSymbols::Function_
			? $this->reflectionProvider->hasFunction(new FullyQualified($name), null)
			: $this->reflectionProvider->hasConstant(new FullyQualified($name), null);
	}

	/**
	 * @return array{class-string, string, string} the extension class, the key and the value while the symbol is absent
	 */
	public static function dependencyOn(string $symbol): array
	{
		[$kind, $name] = NamedSymbols::split($symbol);
		$absent = ValueDependencyCollector::MISSING;
		if ($kind === NamedSymbols::Class_) {
			return [ClassResultCacheValueExtension::class, ClassResultCacheValueExtension::createKey($name), $absent];
		}

		return $kind === NamedSymbols::Function_
			? [FunctionResultCacheValueExtension::class, FunctionResultCacheValueExtension::createKey($name), $absent]
			: [ConstantResultCacheValueExtension::class, ConstantResultCacheValueExtension::createKey($name), $absent];
	}

	/**
	 * @return array<string, array{class-string, string, string}>
	 */
	private function absentIn(string $file, bool $withBodies): array
	{
		// PHPStan's stubs of the symbols PHP has are in its phar.
		if (strncmp($file, 'phar://', 7) === 0 || $this->packages->packageOf($file) !== null) {
			return [];
		}

		try {
			$ast = $this->parser->parseFile($file);

			return $this->among(array_keys($withBodies ? NamedSymbols::in($ast) : NamedSymbols::inDeclarations($ast)));
		} catch (ParserErrorsException $e) {
			return [];
		}
	}

}
