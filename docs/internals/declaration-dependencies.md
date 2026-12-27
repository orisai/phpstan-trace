Maintainer documentation; the user-facing guide is ../../README.md.

# Declaration dependencies

A kept walk is reused while the files it depended on are as they were. An edited body or comment of a file changes
nothing for a walk that only reflected the file, so such a file is compared by what it declares.

## The record of a file

`Support\FileRecords` gives a file one of three records:

- `ofContent()`: the hash of its content;
- `ofCode()`: the same hash and the digest of its code, for an answer that read the bodies of the file and names no
  position in it ([below](#the-digest-of-the-code));
- `ofDeclarations()`: the same hash and the digest of its declarations. The digest is asked for only where the hash
  differs. A file without a digest gets the record of its content, and so does a file of an installed package: an update
  replaces it, a digest of it would only cost the first run.

`FileRecords::join()` makes one record of two: the content wins over the code and the code over the declarations, as
one of the answers rests on it.

A file whose declarations are the same is parsed before the answer is reused: the edited body may hold a syntax error,
and PHPStan reflects nothing of such a file.

## Which read is which

**The rule: a read is of declarations only where it is known to be. Every other read is of the content.** An answer kept
too long is a defect, an answer computed again is not.

`Support\RecordedDependencies::record()` runs a walk and classifies what it depended on:

| Read during the walk | Record |
| --- | --- |
| a class, function or constant PHPStan reflected, and what its declaration refers to | declarations |
| a file an `include` names: PHPStan only asks whether it exists. Its top-level code is in the digest | declarations |
| a trait used by a class of the walked file: PHPStan walks its bodies | content |
| a file that declares a trait, however it was reached | content (no digest) |
| a file an extension declared by `trackFileDependency()` | content |
| an extension declared a class, or PHPStan looked up a class, function or constant by name | declarations; it adds no file PHPStan's dependencies do not name |
| an extension declared a value of a `ResultCacheValueExtension` or a directory: it does not tell which files were read | content of every file of the walk |
| the same, for a value the dependent compares itself (`ExtensionReads`, `$compared`) | declarations |
| an extension describing a class declared any of the above for the class or an ancestor (`DeclarationDependencyTracker`) | as above, for every walk depending on the class |
| any file while `inferPrivatePropertyTypeFromConstructor` is on | content |

The core does not walk into a called body during such a walk. What it derives from a body it reads itself (a trace, a
method summary) goes to the dependent as a list of read files (`Composer::getReadFiles()`), recorded by content.

A dependent wraps the whole walk in `record()`, with everything it asks of the scopes afterwards: an extension may be
asked at any of these points. A walk run within a walk is recorded on its own, and the outer one has to compare what it
took of its answer.

An extension that reads a body has to declare it, as PHPStan requires for its own result cache. A body read by an
extension that declares nothing is seen by nobody: PHPStan's result cache keeps the errors of such a file too.

## The digest of the declarations

`Support\DeclarationDigest` is computed when a record asks for it, most files being no dependency of a walk, and is kept
in the record only: a store shared by processes would hold it or not depending on which of them asked. PHPStan's result
cache compares the exported nodes of a file for the same purpose. They are not enough for a kept walk, which may be
within the file's own classes or read a value: they leave out private members, the values of properties and what a body
tells its callers. So the digest is of every token but whitespace, comments and
the bodies of named functions and methods: all else stays, top-level code, closures outside those bodies, property hooks,
attributes, default values and PHPDoc comments with their layout. `DeclarationDigestTest` holds it to the exported nodes:
an edit that keeps the digest keeps them.

### Comments

- A PHPDoc outside a left out body is in the digest as it is written, an edit of its layout or text included: a tag is
  read by PHPStan and its extensions in ways the digest cannot know.
- A PHPDoc in a left out body (an inline `@var`) types that body only. A walk of the body compares the file by content.
- Any other comment is in no digest, `@phpstan-ignore` included: PHPStan applies it to the findings of the file it is
  in, which an edit analyses again, and a kept walk holds no findings.

### What a body tells its callers

Each of these is in the digest although it is in a body:

| Fact | In the digest |
| --- | --- |
| the function is variadic: it calls `func_get_args()`, `func_get_arg()` or `func_num_args()` | that it does |
| the function is a generator: `yield`, `yield from` | that it is |
| both of the above where the body has a closure or an arrow function, which may be the one they belong to | the body |
| an alias of the three functions (`use function func_get_args as all;`), which hides the call | the file has no digest |
| a class-like, an anonymous class, a named function or a `define()` in a body | the body |
| the bodies of a trait, walked with each class using it | the file has no digest |
| the type of a private property inferred from the constructor | the option is on: every file is recorded by content |
| the line of `__LINE__` and of an anonymous class, a part of its name, outside the left out bodies | the line |
| the data behind `__halt_compiler()` and its offset | the file has no digest |

Not told by a body in PHPStan, so an edit of it may keep the digest:

- a parameter taken by reference: the signature and `@param-out` only;
- `never`: the declared type, `@return never` and the configured early terminating calls only. A call that never returns
  makes no caller never return;
- side effects, purity and thrown types: PHPDoc, a `void` return type and PHPStan's metadata only;
- a missing return type: `mixed`, never inferred from the body;
- static variables, `global` and `$GLOBALS` in a body: PHPStan forgets what a call may change without reading it;
- whether the body throws: BetterReflection tells it (`couldThrow()`), nothing in PHPStan asks.

On a new PHPStan version check what `CleaningVisitor` keeps of a body (PHPStan's own list of what reflection needs of it),
the places calling `Parser::parseFile()` outside the rules, and `ReflectionFunctionAbstract` of BetterReflection.

### Before PHP 8

PHP 7.4 reads an attribute as a comment that hides the rest of its line, a brace or a `trait` too. A file with one has no
digest there.

## The digest of the code

`Support\CodeDigest` is of every token but whitespace and plain comments. Two contents of one digest are parsed into the
same statements in the same order, at other lines and offsets. What else an edit of the layout may tell is in it:

| Fact | In the digest |
| --- | --- |
| two parts of the code share a line, which decides an answer looking for the code of a line | whether they do |
| a plain comment ends a block or a case, where the parser makes a statement (`Nop`) of it | that it does; not at the end of the file, where no statement follows |
| a PHPDoc comment | the comment as it is written |
| the line of `__LINE__` and of an anonymous class, a part of its name | the line |
| an attribute before PHP 8, a comment never closed, the data behind `__halt_compiler()`, a lone `\r` as a line end | the file has no digest |

**The answer must not depend on a position in the file**, which nothing here can check:

- it names no line or offset of it, also not as a number whose file it does not tell;
- it is in no order made of offsets compared as texts: `9` and `10` change places when the code moves by one.

A dependent that cannot tell this of an answer records the file by content.
