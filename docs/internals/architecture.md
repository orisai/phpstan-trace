Maintainer documentation; the user-facing guide is ../../README.md.

# Architecture

## Boundary

This package is the framework-neutral tracing core, extracted from orisai/phpstan-nette (`src/Tracing/` there, with its
history) on 2026-11-29 and depended on by orisai/phpstan-nette and orisai/phpstan-spaghetti. How it works:
[tracing.md](tracing.md); what the extensions may use: [public-api.md](public-api.md); its rulings:
[design-rulings.md](design-rulings.md).

May live here:

- what follows code across methods and files: control flow, calls, the identity of objects, file-level scripts and
  the includes between them;
- the extension points through which a dependent says what matters for its domain;
- the stores of traced answers and the files they depend on.

May not live here:

- knowledge of a framework or a library the analysed code uses: Nette, Latte, Kdyby, forms, components;
- code of a dependent (`OriPhpstan\Nette`, `OriPhpstan\Spaghetti`): a dependent extends the core, never the opposite way.

The core depends only on itself, PHPStan (with the PHP-Parser it bundles) and PHP. `Unit\Architecture\BoundaryTest`
fails on a reference to `Nette`, `Latte`, `Kdyby`, `Symfony`, `Doctrine`, `OriPhpstan\Nette` or `OriPhpstan\Spaghetti` in
`src/`: a qualified
name or an import in code, a qualified name in a PHPDoc comment or a string.
Its configuration, `extension.neon`, names no framework and no `orisai.nette` key either (`BoundaryTest`).

## Configuration

`extension.neon` defines every service under `orisai.trace.*` and the options under `parameters.orisai.trace`
(`testPaths`, `traceModelledBodies`, `buildWorkers`), validated by `TraceConfiguration`; a project or a library is
PHPStan's `%projectType%` (`Support\PackageType`). Every service
is named, so an analysis including the file twice (each dependent includes it) merges the definitions instead of
registering a service twice. The first-party code is the configured `paths` (`orisai.trace.projectPaths`). An extension
contributes through tags: `orisai.trace.bodyModels`, `orisai.trace.includeResolver`, `orisai.trace.traceLabeller`.

