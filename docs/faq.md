# ORM Codegen FAQ {#orm-codegen-faq}

## Why does PHPStan only see Entity? {#repository-type}

Check the generated repository's entity import and `@extends Repository<Profile>`. A custom template that drops the type argument loses the concrete result type across lookups, collections and pagination. If a service accepts the generic interface, carry the same type across that boundary.

```php
use App\Entity\Profile;
use Switon\Orm\RepositoryInterface;

/** @param RepositoryInterface<Profile> $profileRepository */
function displayName(RepositoryInterface $profileRepository, int $id): ?string
{
    return $profileRepository->find($id)?->displayName;
}
```

## Why does SQL refer to displayName instead of display_name? {#naming-camel}

Run `entity:spec` with the same connection and naming option as generation. If `name` and `column` differ, the entity needs `#[Column('display_name')]` on `$displayName`. Check for an older application template that omits the attribute or its import.

## Why does loading a row fail on NULL? {#nullable-columns}

The database metadata used for generation omits nullability. For a nullable `nickname VARCHAR(32)`, change `public string $nickname;` to `public ?string $nickname;` in the application entity. Leave it uninitialized so an omitted field stays distinct from an explicit `null`. Review this change again after regeneration.

## Why was a table skipped? {#skipped-tables}

Read the per-table error above the summary. Check `entity:spec` for composite keys, the reserved class name `Entity`, or columns such as `user_id` and `userId` that both become `$userId` in camel mode. For a property collision, omit `--naming=camel` to keep the original column names.

## Why did the class name differ from the table name? {#class-name-resolution}

Check `entity:list` for an exact mapping on that connection. For a new table, a shared table prefix can place the entity alongside related classes. If a mapping is missing, check the [scan paths](README.md#entity-scan-paths).

## Why did the second run write under @runtime/orm? {#runtime-app}

The first run can populate `@app/Entity`, changing the next decision in [auto mode](README.md#output-mode). Compare the staged files with the application versions before copying them. Set the output mode explicitly for a fixed destination.

## How do I keep customizations across runs? {#override-templates}

Override `@app/templates/generator/Entity.sword` or `@app/templates/generator/Repository.sword`. An existing file configured under `generator.templatePath.Entity` or `generator.templatePath.Repository` in `config/generator.php` takes priority. The generator copies complete single-line constants from the matching application entity. It checks the staged file only when the application source is absent. It does not merge methods, relationships or multiline declarations.

## Why did a full scan include sqlite_sequence? {#internal-tables}

SQLite can create this table for autoincrement counters. To exclude internal tables from shared DB scans, configure the scanner in `switon.yml`. This also affects other consumers of the same scanner.

```yaml
Switon\Db\TableScanner:
  blacklist:
    - 'sqlite_*'
```

For a single table, pass its exact name to [entity:make](README.md#quick-start).
