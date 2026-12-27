Maintainer documentation; the user-facing guide is ../../README.md.

# Editor mode

`phpstan analyse --tmp-file <copy> --instead-of <file>` analyses a temporary copy instead of a file of the project.
`Support\FileReplacement` (`orisai.trace.fileReplacement`) is the one place that knows of it.

## What PHPStan does

- The container parameters `singleReflectionFile` (the copy) and `singleReflectionInsteadOfFile` (the file) hold the
  replacement, in the main process and in every worker. PHPStan reads nothing else to tell the mode.
- The analysed file is the copy: `Scope::getFile()`, `ClassReflection::getFileName()` of a class the copy declares and
  `__DIR__` in it name the copy's path.
- After the analysis the copy's path is replaced by the file's in errors, dependencies and collected data
  (`AnalyseApplication::switchTmpFileInAnalyserResult()`), before the `CollectedDataNode` rules run. A path inside a
  message, a tip or a collected value is not replaced, nor is the path of an error a `CollectedDataNode` rule reports.
- A value of a `ResultCacheValueExtension` is compared at the restore with the one of the last full run, whose keys
  name the project's files.
- The result cache is read and never written.

## Rules

- **Two names**: `toProject()` gives the project's name, for what a user reads, a path is resolved from, a finding is
  reported at or a key holds; `toAnalysed()` gives the name whose content is read. A path entering an index, a key, a
  value or a message goes through the first, a read of a file through the second.
- **The copy stands in the place of its file and nowhere else** (`analysedFiles()`): a list of files read from the
  disk holds the copy instead of the file, and never both, also when the copy lies in an analysed directory.
- **`__DIR__` is the project file's directory** for every path the extensions resolve (`directoryOf()`).
- **A stored answer is never shared with a run without the copy**: `FileHashes::of()` gives the file and its copy a
  marker no content hash equals (`identityOf()`), so an answer read from the copy is found by editor runs of the same
  copy only, and one read from the saved file is not found for the copy. Every store validating its answers by file
  hashes takes them from there.
- **A record of the file or its copy holds no digest** (`FileRecords`): `__DIR__` gives the copy other values than its
  file. A record of the saved file is compared with the digest of what the copy declares, or of its code, so an edited
  body keeps the walks which only reflected the file, and a comment the facts that name no line, as the saved edit does.
- **Facts read from nothing but a file's text** (tokens, declarations) are keyed by the content
  (`FileHashes::ofContent()`), right in either mode.
- **A store a run converges on or commits is not written from a copy**: its content belongs to the saved files.
- **A copy of the same content changes nothing**: the file is read itself and its kept answers are used, so opening a
  file in an editor costs no recomputation.
- **Values equal those of the saved file**: a digest names the project's file, not the copy, so only an edit that
  changes an answer has its dependents analysed again.

## What PHPStan leaves wrong

These are PHPStan's own, seen without any extension:

- `__DIR__` and `__FILE__` in the copy are the copy's, so `require.fileNotFound` and the like are reported for paths
  that exist from the file. A copy beside its file has none of it.
- The errors of a trait's body edited in the copy name the copy, `<copy> (in context of class …)`.
- A run whose errors include one in a trait used by a class of the copy ends with `Errors in traits not yet supported`.
- `ClassResultCacheValueExtension` hashes the path of the file declaring the class or an ancestor, so the files depending
  on a class of the copy are analysed again even for an unchanged copy.
- A class or function the copy no longer declares is still reflected from the saved file.

## Pro and watching

PHPStan Pro and its watching analyse the files saved on the disk, without a replacement and with the result cache
written, so the extensions see a run like any other.
