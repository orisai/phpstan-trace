Maintainer documentation; the user-facing guide is ../../README.md.

# Architecture

## Boundary

This package is the framework-neutral tracing core, to be extracted from orisai/phpstan-nette (`src/Tracing/`) and
depended on by orisai/phpstan-nette and orisai/phpstan-spaghetti.

May live here:

- what follows code across methods and files: control flow, calls, the identity of objects, file-level scripts and
  the includes between them;
- the extension points through which a dependent says what matters for its domain;
- the stores of traced answers and the files they depend on.

May not live here:

- knowledge of a framework or a library the analysed code uses: Nette, Latte, Kdyby, forms, components;
- code of a dependent (`OriPhpstan\Nette`, `OriPhpstan\Spaghetti`): a dependent extends the core, never the opposite way.

The core depends only on itself, PHPStan (with the PHP-Parser it bundles) and PHP. `Unit\Architecture\BoundaryTest`
fails on a reference to `Nette`, `Latte`, `Kdyby`, `OriPhpstan\Nette` or `OriPhpstan\Spaghetti` in `src/`: a qualified
name or an import in code, a qualified name in a PHPDoc comment or a string.
