<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Error;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PHPStan\Analyser\ResultCache\ClassResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\ConstantResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\FunctionResultCacheValueExtension;
use function file_get_contents;
use function strncmp;

/**
 * The symbols (NamedSymbols) a walk looked up by name, found or absent, and those the declarations it depends on rest on,
 * which PHPStan looks up once per process.
 *
 * @phpstan-import-type Values from ExtensionReads
 *
 * @internal
 */
final class SymbolLookups
{

	private const Kinds = [
		ClassResultCacheValueExtension::class => NamedSymbols::Class_,
		FunctionResultCacheValueExtension::class => NamedSymbols::Function_,
		ConstantResultCacheValueExtension::class => NamedSymbols::Constant,
	];

	private AbsentSymbols $absent;

	private Parser $parser;

	private FileReplacement $replacement;

	/** @var array<string, array<string, true>> */
	private array $declared = [];

	public function __construct(AbsentSymbols $absent, Parser $parser, ?FileReplacement $replacement = null)
	{
		$this->absent = $absent;
		$this->parser = $parser;
		$this->replacement = $replacement ?? new FileReplacement();
	}

	/**
	 * Forgets the contents of the files, which may be others in the next build.
	 */
	public function reset(): void
	{
		$this->declared = [];
	}

	/**
	 * @param Values $values what the walk declared
	 * @return array<string, true>
	 */
	public function ofWalk(array $values): array
	{
		$symbols = [];
		foreach ($values as [$extension, $key]) {
			$kind = self::Kinds[$extension] ?? null;
			if ($kind !== null) {
				$symbols[$kind . ' ' . $key] = true;
			}
		}

		return $symbols;
	}

	/**
	 * The symbols the declarations of the file rest on: every absent one, a found one where what it declares is read.
	 *
	 * @return array<string, true>
	 */
	public function ofDeclarations(string $file): array
	{
		return $this->declared[$file] ??= $this->declaredIn($file);
	}

	/**
	 * @return array<string, true>
	 */
	private function declaredIn(string $file): array
	{
		// PHPStan's stubs of the symbols PHP has.
		if (strncmp($file, 'phar://', 7) === 0) {
			return [];
		}

		try {
			$ast = $this->parser->parse((string) @file_get_contents($this->replacement->toAnalysed($file)));
		} catch (Error $e) {
			return [];
		}

		$symbols = [];
		$named = NamedSymbols::inDeclarations((new NodeTraverser(new NameResolver()))->traverse($ast ?? []));
		foreach ($named as $symbol => $isRead) {
			if ($isRead || !$this->absent->isPresent($symbol)) {
				$symbols[$symbol] = true;
			}
		}

		return $symbols;
	}

}
