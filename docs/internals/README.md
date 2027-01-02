Maintainer documentation; the user-facing guide is ../../README.md.

# Maintainer documentation

- [architecture.md](architecture.md): the boundary of the core, its configuration, spawned workers and the container key
- [public-api.md](public-api.md): what is public, its names and options, and their stability
- [tracing.md](tracing.md): path tracing, from summaries and calls to body models, composing, limitations and cost
- [semantics.md](semantics.md): the facts the core owns, their tiers and the control-flow rules, each with its reason
- [semantics-measurements.md](semantics-measurements.md): the measurements behind the semantics and how to repeat them
- [declaration-dependencies.md](declaration-dependencies.md): what a kept walk is compared by, a file's content or its
  declarations, what an answer depends on outside its file, and the facts a body tells its callers
- [class-hierarchy.md](class-hierarchy.md): the class hierarchy of the scanned code and effective finality
- [editor-mode.md](editor-mode.md): how the core reads the temporary copy PHPStan's editor mode analyses instead of a file
- [phpdoc-tags.md](phpdoc-tags.md): reading a PHPDoc tag, the order of the prefixed ones and how to add a tag
- [object-identity.md](object-identity.md): when an object id is safe to key by, and the allowed patterns
- [phpstan-2.4.md](phpstan-2.4.md): what PHPStan 2.4 changes for the core and the internal symbols to check on upgrades
- [supported-versions.md](supported-versions.md): the PHPStan and php-parser releases checked, and how to check a new one
- [testing.md](testing.md): temporary files, test containers, the test domain and the generated bodies
- [coverage-gaps.md](coverage-gaps.md): the coverage check and how to answer its failures
- [gates.md](gates.md): recording and checking every CI gate per tree
- [text-rules.md](text-rules.md): the text check of comments and docs and how to answer its failures
- [follow-ups.md](follow-ups.md): open work by area
- [upstream-reports/](upstream-reports/): drafts of PHPStan issues
