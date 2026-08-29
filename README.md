# Switon ORM Codegen Package

[![Codegen CI](https://img.shields.io/github/actions/workflow/status/switon-php/orm-codegen/ci.yml?branch=main&label=Codegen%20CI)](https://github.com/switon-php/orm-codegen/actions/workflows/ci.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](https://www.php.net/)

Generate a typed Switon repository and its entity from a database table. A column such as `display_name` can become `$profile->displayName` while SQL keeps using the original column name.

```bash
composer require --dev switon/orm-codegen
bash bin/console entity:spec --connection=default --table=profile --naming=camel
bash bin/console entity:make profile --connection=default --naming=camel
```

The optional preview shows the proposed class, keys and column mappings. Generation reuses existing mappings on the selected connection and prints the output directory. **Files at the target paths are overwritten.**

For a new `profile` table, the built-in template generates `ProfileRepository` with `@extends Repository<Profile>`. PHPStan can follow the entity through a lookup, a keyed collection or a page.

```php
// Given a ProfileRepository $profileRepository and a Switon\Orm\Page $page
$profile = $profileRepository->find(42);                 // Profile|null
$byId = $profileRepository->allBy([], 'profileId');      // array<int|string, Profile>
$items = $profileRepository->paginate($page)->items;     // Each item is a Profile
```

[Generation guide](docs/README.md) · [FAQ](docs/faq.md) · [Design](docs/design.md)

## License

MIT.
