Maintainer documentation; the user-facing guide is ../../README.md.

# Reading a PHPDoc tag

PHPStan reads the same thing from several tags: `@phpstan-var` counts over `@psalm-var`, that over `@phan-var`, that over
`@var`, whatever their order in the comment. Code reading a tag PHPStan reads too has to take the same one, or a finding
contradicts PHPStan's own type.

1. **Take PHPStan's resolved PHPDoc where there is one**: `FileTypeMapper::getResolvedPhpDoc()` or the PHPDoc of a
   reflection. It has the order, the names resolved and the templates.
2. **Where the text is read**, without types, for the line of a tag or from native reflection, take the tags from
   `Support\PhpDocTags` only: a list of names per tag, the one that counts last.
   - `matches()` and `grouped()` give what follows the tags, the strongest last: the last match for the same variable is
     the one PHPStan takes;
   - `pattern()` is the part of a regular expression for a pattern of one's own, `rank()` then compares two tags;
   - `templates()` gives the template tags, which differ: the first tag of the strongest prefix counts, the variance being
     no part of the strength.
3. **A tag only a framework or a package reads at run time has no prefixed form there**: match it plainly.

`Unit\Architecture\PhpDocTagReadsTest` of each package fails on a standard tag matched by hand in `src/`; it lists the
places that may, each with its reason.

## What the text cannot tell

PHPStan skips a `@psalm-` tag whose type it cannot resolve and takes the next weaker one. Of a nameless and a named
`@var` in one comment it takes the nameless one.

## Adding a tag

PHPStan exposes no list: the names stand in the loops of `PHPStan\PhpDoc\PhpDocNodeResolver`, one method per tag
(`resolveVarTags()`, `resolveParamTags()`, …), and the priority of templates in
`FileTypeMapper::chooseTemplateTagValueNodesByPriority()`. To add one:

1. Copy the names of its method into a constant of `PhpDocTags`, the one that counts last. Most loops overwrite, so their
   order is the constant's; one that returns at the first tag found (`resolveThrowsTags()`) is the reverse.
2. Add it to `PhpDocTagsTest::provideTags()`, which compares the names with PHPStan's source and the order with what
   PHPStan resolves. A PHPStan release reading another tag fails there.
3. Add its name to the pattern of `PhpDocTagReadsTest` in each package.

## The package's own tags

Every package has one prefix (`@orisai-trace-`, `@orisai-nette-`, `@orisai-spaghetti-`) and one spelling per tag, so
nothing decides between two. It says of each tag, in a `Support\PackageTag` (`TagDefinition` is the usual one):

| | |
|---|---|
| name | with its `@` |
| targets | a class, a method, the doc comment describing the file |
| inheritance | inherited and replaced, added up, or none: a subclass, an override or another file repeats it |
| enabled | a known tag the configuration does not read is not judged |
| operands | whether anything may follow it |
| `misplaced()`, `repeated()` | the findings, with the package's identifiers; `repeated()` has none for a tag each occurrence of which counts |

`Support\TagRegistry` holds the tags of a package and checks each written one (`Support\WrittenTags`):

| What is wrong | Identifier | Said by |
|---|---|---|
| an unknown name, with the tags that exist or the nearest one | `orisai.<package>.unknownTag` | the registry |
| a declaration that is none of its targets | of the tag | the registry |
| a tag repeating another one of its doc comment | of the tag | the registry, `repeated()` |
| operands that do not parse, whatever the tag | `orisai.<package>.invalidTag` | the registry, `checkOperands()`, for a tag taking none, otherwise the package with `invalid()` |
| operands that parse and name what does not exist or does not fit | one of its own for each | the package |
| a tag nothing uses | of the tag | the package, `Support\UsableTag` |

As in PHPStan, where every tag that does not parse is `phpDoc.parseError` and each wrong name has an identifier of its
own. Why a tag is not read on this class or method, what its operands mean and whether it is used is the package's own
check, as it needs its types. A tag is unused only where the whole project is known: a closed project, analysed whole.

A new tag is a definition in its package's registry; nothing else makes it known.
