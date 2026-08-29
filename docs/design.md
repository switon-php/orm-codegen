# Design Rationale {#design-rationale}

## What can a preview promise? {#inspect-before-writing}

`entity:list` reads the application's existing classes. `entity:spec` reads the database. Neither command is a prerequisite for `entity:make`. Generation reads the schema again, so a migration between commands can change the result.

Preview and generation share the same property definitions. A property has two names because PHP code and SQL use different identifiers. For example, the primary key list can contain `profileId` while the column remains `profile_id`. The generated mapping preserves that distinction for both reads and writes.

## Why scope names to a connection? {#reuse-mapping-first}

An archive and a live database can both contain `orders`. Reusing the first class found across both connections could send regenerated code into the wrong namespace. The command limits exact and prefix matches to the selected connection. A staged `App\Entity\Shop\User` and `App\Areas\Shop\Entity\User` both target `Entity/Shop/User.php`. Within one run the first write wins and the command reports the later collision. Separate runs can still replace those files.

## Why one generic annotation? {#repository-types}

The generated repository supplies the entity type once. The ORM already describes how that type flows through each method. Duplicating those signatures in every generated class would require regeneration whenever the ORM changes. A regression test runs PHPStan against generated files and a caller, including the items returned by a paginator's `toArray()`.

## Why stage regenerated files? {#keep-output-local}

Generated classes often acquire application-specific relationships or methods. The default output decision uses the contents of `@app/Entity` as a signal to stage output for comparison. It does not inspect every area or check each target for edits. Use [runtime mode](README.md#output-mode) when application files must stay untouched. The command can still add missing rows to `docs/entities.md`.

## Where do repeatable changes belong? {#customization-file-based}

Keep reusable class behavior in the shared entity base and repeated source changes in [template overrides](faq.md#override-templates). An override replaces the complete template, so review column mappings and the repository type argument when upgrading.
