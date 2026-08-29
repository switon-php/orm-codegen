# ORM Codegen Package {#orm-codegen-package}

`switon/orm-codegen` reads a live database schema and generates a Switon entity and repository for each selected table.

## Installation {#installation}

```bash
composer require --dev switon/orm-codegen
```

## Quick Start {#quick-start}

Run these commands from an application with a configured database connection.

```bash
bash bin/console entity:list
bash bin/console entity:spec --connection=default --table=profile --naming=camel
bash bin/console entity:make profile --connection=default --naming=camel
```

Only the last command writes files. You can run it directly. Omit the positional table name to process all scanned tables on that connection. Check the printed output directory and the final generated and skipped counts.

## Core Concepts {#core-concepts}

### Preview Commands {#preview-commands}

| Command | What it answers | Default scope |
| --- | --- | --- |
| `entity:list` | Which PHP classes already map to tables? | All scanned entity classes |
| `entity:spec` | What class, property names, types and keys would this schema produce? | All configured connections |
| `entity:make` | Where were the files written and which tables failed? | The `default` connection |

Both inspection commands are hidden from the normal command list. Find both in `bash bin/console tool:list` or `bash bin/console list --all`. For compact JSON add `--plain` to `entity:spec`. A single `--table=profile` matches the prefix `profile*`. A comma-separated list selects exact names. The positional table in `entity:make profile` is exact.

### Generation Flow {#generation-flow}

Existing mappings on the selected connection take precedence. For a new table the resolver can reuse a related table's namespace or infer an area. A shared `@app/Entity/Entity.php` becomes the base class when present. Otherwise the class extends `Switon\Orm\Entity`.

With `--naming=camel`, a `display_name VARCHAR(60)` column appears in the preview as follows.

```json
{"name":"displayName","column":"display_name","phpType":"string","maxLength":60}
```

For a `profile` table with an integer primary key `profile_id` and a required `display_name`, the generated entity looks like this. Without `--naming=camel`, property names keep their column names.

```php
namespace App\Entity;

use Switon\Orm\Attribute\Column;
use Switon\Orm\Attribute\Id;
use Switon\Orm\Attribute\NamingStrategy;
use Switon\Orm\Attribute\Table;
use Switon\Orm\Entity;
use Switon\Validating\Attribute\MaxLength;

#[NamingStrategy(NamingStrategy::CAMEL)]
#[Table('profile')]
class Profile extends Entity
{
    #[Id]
    #[Column('profile_id')]
    public int $profileId;

    #[Column('display_name')]
    #[MaxLength(60)]
    public string $displayName;
}
```

The preview's `primaryKey` contains property names. Composite keys appear in full. Generation reports and skips those tables because the repository expects a single key. Without a declared key, the generated class has no `#[Id]`. Check that the ORM can infer `id` or a table-derived key before using key-based lookups.

Review [nullable columns](faq.md#nullable-columns) before loading rows. The preview reports PHP types derived from SQL type names alone.

### Repository types {#repository-types}

```php
namespace App\Repository;

use App\Entity\Profile;
use Switon\Orm\Repository;

/** @extends Repository<Profile> */
class ProfileRepository extends Repository
{
}
```

For this repository, `get()` returns `Profile` or throws, and `find()` returns `Profile|null`. The same type reaches `createMany()` elements, `allBy()` values and `paginate()` items. Keep the import and generic annotation together when overriding the repository template.

### Output Mode {#output-mode}

`Switon\OrmCodegen\Generator\OutputDirectoryResolver` selects one target per run. **Existing target files are replaced.** The command also updates `@root/docs/entities.md`.

| Mode | Directory |
| --- | --- |
| `auto` | `@app` until `@app/Entity` contains a subdirectory or a PHP file other than `Entity.php`, then `@runtime/orm` |
| `app` | `@app` |
| `runtime` | `@runtime/orm` |

## Configuration {#configuration}

### Entity Scan Paths {#entity-scan-paths}

Pair each filesystem glob with its class pattern in `switon.yml`. Include the default paths you still need when replacing the list.

```yaml
Switon\OrmCodegen\EntityScanner:
  paths:
    '@app/Entity/*.php': 'App\Entity\*'
    '@app/Areas/*/Entity/*.php': 'App\Areas\*\Entity\*'
    '@app/Domain/*/Entity/*.php': 'App\Domain\*\Entity\*'
```

## Next {#next}

[FAQ](faq.md#orm-codegen-faq) · [Design rationale](design.md#design-rationale) · [ORM package](https://github.com/switon-php/orm/blob/main/docs/README.md)
