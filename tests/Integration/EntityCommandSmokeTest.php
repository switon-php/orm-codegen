<?php

declare(strict_types=1);

namespace Switon\OrmCodegen\Tests\Integration;

use Switon\Core\PathAliasInterface;
use Switon\Db\ClientInterface;
use Switon\Di\Factory;
use Switon\Orm\Page;
use Switon\OrmCodegen\Command\EntityCommand;
use Switon\OrmCodegen\EntityScannerInterface;
use Switon\OrmCodegen\Generator\OutputDirectoryResolverInterface;
use Switon\OrmCodegen\Tests\TestCase;
use Switon\Testing\Mock\MockConsole;
use Stringable;

class EntityCommandSmokeTest extends TestCase
{
    protected string $tmpDir;
    protected string $outputDir;
    protected string $tableName;
    protected string $entityClass;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir() . '/orm-codegen-smoke-' . uniqid('', true);
        $this->outputDir = $this->tmpDir . '/generated';
        $this->tableName = 'zcodegensmoke_' . substr((string)uniqid('', false), -8);
        $this->entityClass = $this->pascalize($this->tableName);
        mkdir($this->tmpDir, 0777, true);

        $this->prepareAliasesForIsolatedDocWrite();
        $this->prepareDatabase();
        $this->prepareCommandDependencies();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    public function testMakeActionGeneratesEntityAndRepositoryFilesFromRealSqliteSchema(): void
    {
        $command = $this->container->get(EntityCommand::class);
        $command->makeAction($this->tableName, 'default', '');

        $entityPath = $this->outputDir . '/Entity/' . $this->entityClass . '.php';
        $repositoryPath = $this->outputDir . '/Repository/' . $this->entityClass . 'Repository.php';
        $docPath = $this->tmpDir . '/docs/entities.md';

        $this->assertFileExists($entityPath);
        $this->assertFileExists($repositoryPath);
        $this->assertFileExists($docPath);

        $entityCode = (string)file_get_contents($entityPath);
        $repositoryCode = (string)file_get_contents($repositoryPath);
        $doc = (string)file_get_contents($docPath);

        $this->assertStringContainsString('class ' . $this->entityClass, $entityCode);
        $this->assertStringContainsString("#[Table('{$this->tableName}')]", $entityCode);
        $this->assertStringContainsString('class ' . $this->entityClass . 'Repository', $repositoryCode);
        $this->assertStringContainsString("| {$this->tableName} | {$this->entityClass} | |", $doc);
    }

    public function testStagedConstantsDoNotOverrideApplicationSourceOrCrossNamespaces(): void
    {
        $staged = $this->tmpDir . '/runtime/orm/Entity';
        mkdir($staged, 0777, true);
        $file = '/' . $this->entityClass . '.php';
        $command = $this->container->get(EntityCommand::class);
        foreach (['Other', 'App\Entity'] as $namespace) {
            if ($namespace === 'App\Entity') {
                mkdir($this->tmpDir . '/app/Entity', 0777, true);
                file_put_contents($this->tmpDir . '/app/Entity' . $file, "<?php\nnamespace App\\Entity;\nclass {$this->entityClass} {}\n");
            }
            file_put_contents($staged . $file, "<?php\nnamespace $namespace;\nclass {$this->entityClass} {\n    public const OLD = 1;\n}\n");
            $command->makeAction($this->tableName);
            self::assertStringNotContainsString('const OLD', (string)file_get_contents($this->outputDir . '/Entity' . $file));
        }
    }

    public function testRepeatedGenerationKeepsTheMappingTableIntact(): void
    {
        $this->container->get(ClientInterface::class)->executeUpdate('CREATE TABLE posts (id INTEGER PRIMARY KEY)');
        $command = $this->container->get(EntityCommand::class);
        $command->makeAction('posts');
        $command->makeAction($this->tableName);
        $command->makeAction('posts');
        $doc = (string)file_get_contents($this->tmpDir . '/docs/entities.md');
        self::assertStringEndsWith(
            "| Table | Entity | Notes |\n| --------------- | ------------- | -------------------- |\n"
            . "| posts | Posts | |\n| {$this->tableName} | {$this->entityClass} | |\n",
            $doc
        );
    }

    public function testReservedBaseAndDuplicateCamelPropertiesAreSkipped(): void
    {
        $db = $this->container->get(ClientInterface::class);
        $db->executeUpdate('CREATE TABLE entity (id INTEGER PRIMARY KEY)');
        $db->executeUpdate('CREATE TABLE conflicts (user_id INTEGER, userId INTEGER)');
        mkdir($this->outputDir . '/Entity', 0777, true);
        $base = $this->outputDir . '/Entity/Entity.php';
        file_put_contents($base, 'shared base');
        $this->container->get(EntityCommand::class)->makeAction(naming: 'camel');
        self::assertSame('shared base', file_get_contents($base));
        self::assertFileDoesNotExist($this->outputDir . '/Entity/Conflicts.php');
        self::assertFileDoesNotExist($this->outputDir . '/Repository/ConflictsRepository.php');
        self::assertStringContainsString('Generated: 1, Skipped: 2', implode("\n", $this->container->get(MockConsole::class)->getOutput()));
    }

    public function testBatchDoesNotOverwriteAnEarlierStagedPair(): void
    {
        $db = $this->container->get(ClientInterface::class);
        $db->executeUpdate('CREATE TABLE customers (id INTEGER PRIMARY KEY)');
        $db->executeUpdate('CREATE TABLE members (id INTEGER PRIMARY KEY)');
        $this->container->set(EntityScannerInterface::class, new class () implements EntityScannerInterface {
            public function scan(): array
            {
                return ['default' => [
                    'customers' => 'App\Entity\Shop\User',
                    'members' => 'App\Areas\Shop\Entity\User',
                ]];
            }
        });
        $this->container->make(EntityCommand::class)->makeAction();
        $output = implode("\n", $this->container->get(MockConsole::class)->getOutput());
        self::assertStringContainsString('already generated for', $output);
        self::assertStringContainsString('Generated: 2, Skipped: 1', $output);
        self::assertFileExists($this->outputDir . '/Entity/Shop/User.php');
        self::assertFileExists($this->outputDir . '/Repository/Shop/UserRepository.php');
    }

    public function testCamelPropertiesRoundTripThroughTheGeneratedRepository(): void
    {
        $console = new class () extends MockConsole {
            public string $json = '';

            public function write(string|Stringable $message, array $context = [], int $options = 0): void
            {
                $this->json .= $message;
            }
        };
        $this->container->set(\Switon\Core\ConsoleInterface::class, $console);
        $command = $this->container->make(EntityCommand::class);
        $command->specAction('default', true, $this->tableName, 'camel');
        $spec = json_decode($console->json, true, flags: JSON_THROW_ON_ERROR)['default'][0];
        self::assertSame(['profileId'], $spec['primaryKey']);
        self::assertSame('displayName', $spec['properties'][1]['name']);
        self::assertSame('display_name', $spec['properties'][1]['column']);

        $command->makeAction($this->tableName, 'default', 'camel');
        require $this->outputDir . '/Entity/' . $this->entityClass . '.php';
        require $this->outputDir . '/Repository/' . $this->entityClass . 'Repository.php';

        $repository = $this->container->make('App\\Repository\\' . $this->entityClass . 'Repository');
        $entity = new $spec['class']();
        $entity->displayName = 'Ada';
        $id = $repository->create($entity)->profileId;
        self::assertSame('Ada', $repository->get($id)->displayName);
        $entity->displayName = 'Grace';
        $repository->update($entity);
        self::assertSame('Grace', $repository->find($id)->displayName);
        self::assertInstanceOf($spec['class'], $repository->paginate(Page::of(1))->items[0]);
    }

    public function testGeneratedRepositoryPreservesEntityTypesForCallers(): void
    {
        $this->container->get(EntityCommand::class)->makeAction($this->tableName, 'default', 'camel');
        $consumer = <<<'PHP'
            <?php
            use App\Entity\MODEL as Profile;
            use App\Repository\MODELRepository as Profiles;
            use Switon\Orm\Page;
            use function PHPStan\Testing\assertType;

            function checkTypes(Profiles $repo, Profile $profile, Page $page): void
            {
                assertType(Profile::class, $repo->get(1));
                assertType('string', $repo->get(1)->displayName);
                assertType(Profile::class . '|null', $repo->find(1));
                assertType(Profile::class . '|null', $repo->first([]));
                assertType(Profile::class, $repo->firstOrFail([]));
                assertType(Profile::class, $repo->all()[0]);
                assertType(Profile::class, $repo->allBy([], 'profileId')[1]);
                assertType(Profile::class, $repo->paginate($page)->items[0]);
                assertType(Profile::class, $repo->paginate($page)->toArray()['items'][0]);
                assertType(Profile::class, $repo->fill([]));
                assertType(Profile::class, $repo->save($profile));
                assertType(Profile::class, $repo->create($profile));
                assertType(Profile::class, $repo->createMany([$profile])[0]);
                assertType(Profile::class, $repo->put($profile));
                assertType(Profile::class, $repo->update($profile));
                assertType(Profile::class, $repo->updateById(1, []));
                assertType(Profile::class, $repo->delete($profile));
                assertType(Profile::class . '|null', $repo->deleteById(1));
            }
            PHP;
        file_put_contents($this->outputDir . '/Consumer.php', str_replace('MODEL', $this->entityClass, $consumer));
        $package = dirname(__DIR__, 2);
        $phpstan = $package . '/vendor/bin/phpstan';
        if (!is_file($phpstan)) {
            $phpstan = dirname($package, 2) . '/vendor/bin/phpstan';
        }
        $args = [
            PHP_BINARY, $phpstan, 'analyse', '-c', $package . '/phpstan.neon',
            '--no-progress', '--error-format=raw', $this->outputDir,
        ];
        exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
    }

    public function testCompositeKeyIsVisibleButDoesNotGenerateAnInvalidPair(): void
    {
        $this->container->get(ClientInterface::class)->executeUpdate(
            'CREATE TABLE memberships (user_id INTEGER, team_id INTEGER, PRIMARY KEY(user_id, team_id))'
        );
        $spec = $this->container->get(\Switon\OrmCodegen\Generator\EntityGeneratorInterface::class)
            ->getTableSpec('default', 'memberships', 'camel');
        self::assertSame(['userId', 'teamId'], $spec['primaryKey']);
        $this->container->get(EntityCommand::class)->makeAction();
        $output = implode("\n", $this->container->get(MockConsole::class)->getOutput());
        self::assertStringContainsString('composite primary key', $output);
        self::assertStringContainsString('Generated: 1, Skipped: 1', $output);
        self::assertFileDoesNotExist($this->outputDir . '/Entity/Memberships.php');
        self::assertFileDoesNotExist($this->outputDir . '/Repository/MembershipsRepository.php');
        self::assertFileExists($this->outputDir . '/Entity/' . $this->entityClass . '.php');
    }

    protected function prepareAliasesForIsolatedDocWrite(): void
    {
        /** @var PathAliasInterface $pathAlias */
        $pathAlias = $this->container->get(PathAliasInterface::class);

        $appPath = $this->tmpDir . '/app';
        $vendorPath = $pathAlias->resolve('@vendor');
        $runtimePath = $this->tmpDir . '/runtime';

        $pathAlias->set('@root', $this->tmpDir);
        $pathAlias->set('@app', $appPath);
        $pathAlias->set('@vendor', $vendorPath);
        $pathAlias->set('@runtime', $runtimePath);
    }

    protected function prepareDatabase(): void
    {
        $this->container->set(ClientInterface::class, new Factory([
            'default' => ['uri' => 'sqlite::memory:'],
        ]));

        $client = $this->container->get(ClientInterface::class);
        $client->executeUpdate(
            "CREATE TABLE {$this->tableName} (
                profile_id INTEGER PRIMARY KEY,
                display_name VARCHAR(60) NOT NULL
            )"
        );
    }

    protected function prepareCommandDependencies(): void
    {
        $this->container->set(
            OutputDirectoryResolverInterface::class,
            new class ($this->outputDir) implements OutputDirectoryResolverInterface {
                protected string $outputDir;

                public function __construct(string $outputDir)
                {
                    $this->outputDir = $outputDir;
                }

                public function resolve(): string
                {
                    return $this->outputDir;
                }
            }
        );

        $this->container->set(
            EntityScannerInterface::class,
            new class () implements EntityScannerInterface {
                public function scan(): array
                {
                    return [];
                }
            }
        );
    }

    protected function removeDirectory(string $path): void
    {
        if ($path === '' || !is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $child = $path . '/' . $item;
            if (is_dir($child)) {
                $this->removeDirectory($child);
            } elseif (is_file($child)) {
                unlink($child);
            }
        }

        rmdir($path);
    }

    protected function pascalize(string $name): string
    {
        $parts = explode('_', $name);
        $class = '';
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $class .= ucfirst($part);
        }
        return $class;
    }
}
