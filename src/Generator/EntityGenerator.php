<?php

declare(strict_types=1);

namespace Switon\OrmCodegen\Generator;

use ParseError;
use Switon\Core\Attribute\Autowired;
use Switon\Core\FilesystemInterface;
use Switon\Core\PathAliasInterface;
use Switon\Core\Naming;
use Switon\Db\Client;
use Switon\Db\ClientInterface;
use Switon\Di\NamedLookupInterface;
use Switon\Orm\Attribute\Column;
use Switon\Orm\Attribute\Connection;
use Switon\Orm\Attribute\Id;
use Switon\Orm\Attribute\NamingStrategy;
use Switon\Orm\Attribute\Table;
use Switon\OrmCodegen\Exception;
use Switon\OrmCodegen\Exception\TemplateCompilationException;
use Throwable;

use function in_array;
use function preg_match;
use function preg_replace;
use function substr;

/**
 * Entity generator service for generating Entity classes from database tables.
 *
 * Guidance: keep entity generation metadata-driven so table structure, naming mode, and template choice stay centralized here.
 *
 * @see \Switon\OrmCodegen\Command\EntityCommand Typical consumer
 * @see \Switon\OrmCodegen\Generator\TemplateCompilerInterface
 * @see \Switon\OrmCodegen\Exception\TemplateCompilationException
 * @see \Switon\Orm\Attribute\Table Generated code marker
 */
class EntityGenerator implements EntityGeneratorInterface
{
    #[Autowired] protected FilesystemInterface $filesystem;
    #[Autowired] protected PathAliasInterface $pathAlias;
    /** @var NamedLookupInterface<ClientInterface> */
    #[Autowired] protected NamedLookupInterface $namedLookup;
    #[Autowired] protected TemplateCompilerInterface $compiler;
    #[Autowired] protected FilePathGeneratorInterface $filePathGenerator;

    /**
     * Returns the machine-readable entity spec for one table without generating PHP source.
     * Both commands use property names for primary keys and retain the original column for SQL.
     *
     * @param string $connection Database connection name
     * @param string $table Table name
     * @param string $naming Naming strategy: 'camel' or '' for original
     *
     * @return array{className: string, primaryKey: array<string>, properties: list<array{name: string, column: string, phpType: string, maxLength: int|null}>}
     */
    public function getTableSpec(string $connection, string $table, string $naming = ''): array
    {
        $db = $this->namedLookup->by(ClientInterface::class, $connection);
        $metadata = $db->getMetadata($table);
        $tableFields = (array)$metadata[Client::METADATA_ATTRIBUTES];
        $primaryKeys = (array)$metadata[Client::METADATA_PRIMARY_KEY];
        $camelized = ($naming === 'camel');
        $auditColumns = ['created_at', 'updated_at', 'deleted_at'];

        $properties = [];
        foreach ($tableFields as $fieldName => $dbType) {
            $name = $camelized ? Naming::camel($fieldName) : $fieldName;
            $maxLength = $this->extractStringLength($dbType);
            $isAudit = in_array($fieldName, $auditColumns, true);
            $properties[] = [
                'name' => $name,
                'column' => $fieldName,
                'phpType' => $this->dbTypeToPhpType($dbType),
                'maxLength' => ($maxLength !== null && !$isAudit) ? $maxLength : null,
            ];
        }

        $pkNames = array_map(
            static fn (string $col) => $camelized ? Naming::camel($col) : $col,
            $primaryKeys
        );

        return [
            'className' => Naming::pascal($table),
            'primaryKey' => $pkNames,
            'properties' => $properties,
        ];
    }

    /**
     * Generates entity class code for one database table.
     *
     * @param string $connection Database connection name
     * @param string $table Table name
     * @param string $namespace Entity namespace
     * @param string $className Entity class name
     * @param string $naming Naming strategy: 'camel' or '' for original
     *
     * @return string Generated Entity class code
     */
    public function generate(
        string $connection,
        string $table,
        string $namespace,
        string $className,
        string $naming = ''
    ): string {
        $spec = $this->getTableSpec($connection, $table, $naming);
        $primaryKeys = $spec['primaryKey'];
        if (count($primaryKeys) > 1) {
            Exception::raise('Cannot generate {table} with a composite primary key', ['table' => $table]);
        }

        $uses = [];
        $attributes = [];
        if (!$this->filesystem->exists('@app/Entity/Entity.php')) {
            $uses[] = 'Switon\Orm\Entity';
        } elseif ($namespace !== 'App\Entity') {
            $uses[] = 'App\Entity\Entity';
        }

        if ($connection !== 'default') {
            $uses[] = Connection::class;
            $attributes[] = "#[Connection('$connection')]";
        }

        if (!empty($primaryKeys)) {
            $uses[] = Id::class;
        }

        $uses[] = Table::class;

        if ($naming === 'camel') {
            $uses[] = NamingStrategy::class;
            $attributes[] = '#[NamingStrategy(NamingStrategy::CAMEL)]';
        }

        // Get constants from existing file if exists
        $constants = $this->getConstantsFromFile($namespace, $className);

        $fieldData = $spec['properties'];
        $columns = [];
        foreach ($fieldData as $i => $field) {
            $name = $field['name'];
            if (isset($columns[$name])) {
                Exception::raise('Cannot generate {table}: columns {first} and {second} map to the same property {name}', [
                    'table' => $table,
                    'first' => $columns[$name],
                    'second' => $field['column'],
                    'name' => $name,
                ]);
            }
            $columns[$name] = $field['column'];
            $fieldData[$i]['isPrimaryKey'] = in_array($field['name'], $primaryKeys, true);
            if ($field['column'] !== $field['name']) {
                $uses[] = Column::class;
            }
            if ($field['maxLength'] !== null) {
                $uses[] = 'Switon\Validating\Attribute\MaxLength';
            }
        }
        $uses = array_values(array_unique($uses));

        // Prepare template variables
        $vars = [
            'namespace' => $namespace,
            'uses' => $uses,
            'attributes' => $attributes,
            'tableAttribute' => "#[Table('$table')]" . PHP_EOL,
            'className' => $className,
            'baseClass' => 'Entity',
            'constants' => $constants,
            'fields' => $fieldData,
        ];

        // Get template path
        $templatePath = $this->getTemplatePath('Entity');

        $template = $this->filesystem->read($templatePath);
        if ($template === '') {
            TemplateCompilationException::raise('Template file is empty: {templatePath}', [
                'templatePath' => $templatePath,
            ]);
        }

        // Compile template
        $compiled = $this->compiler->compileString($template);

        if ($fieldData === []) {
            TemplateCompilationException::raise('Invalid fields data for table: {table}', ['table' => $table]);
        }

        // Execute compiled template
        ob_start();
        extract($vars, EXTR_SKIP);
        try {
            eval('?>' . $compiled);
            $generated = ob_get_contents();
        } catch (ParseError $e) {
            TemplateCompilationException::raise(
                'Template compilation error: {error}. Preview: {compiledPreview}',
                [
                    'error' => $e->getMessage(),
                    'templatePath' => $templatePath,
                    'compiledPreview' => substr($compiled, 0, 800),
                ],
                previous: $e
            );
        } finally {
            ob_end_clean();
        }

        $code = "<?php\n\ndeclare(strict_types=1);\n\n" . $generated;

        // Format code: ensure { is on new line after extends
        return preg_replace('/\bextends\s+(\S+)\s*\{/', "extends $1\n{", $code);
    }

    /**
     * Resolves the entity template path using config, app override, then package fallback priority.
     *
     * Lookup priority:
     * 1. Config specified path (config/generator.php)
     * 2. @app/templates/generator/{templateName}.sword
     * 3. @switon.orm-codegen.resources/templates/{templateName}.sword
     *
     * @param string $templateName Template name (Entity or Repository)
     *
     * @return string Template file path
     */
    protected function getTemplatePath(string $templateName): string
    {
        // Load config if exists
        $configPath = '@app/config/generator.php';
        try {
            $configExists = $this->filesystem->exists($configPath);
        } catch (Throwable) {
            $configPath = '@root/config/generator.php';
            $configExists = $this->filesystem->exists($configPath);
        }

        if ($configExists) {
            $config = require $this->pathAlias->resolve($configPath);
            if (isset($config['generator']['templatePath'][$templateName])) {
                $configuredPath = $config['generator']['templatePath'][$templateName];
                if ($configuredPath && $this->filesystem->exists($configuredPath)) {
                    return $configuredPath;
                }
            }
        }

        // Check app template directory
        $appTemplatePath = "@app/templates/generator/$templateName.sword";
        if ($this->filesystem->exists($appTemplatePath)) {
            return $appTemplatePath;
        }

        return '@switon.orm-codegen.resources/templates/' . $templateName . '.sword';
    }

    /** Reuse complete single-line constants from the matching entity, preferring application source. */
    protected function getConstantsFromFile(string $namespace, string $entityName): string
    {
        foreach (['@app', '@runtime/orm'] as $directory) {
            $file = $this->filePathGenerator->getEntityPath($directory, $namespace, $entityName);
            if (!$this->filesystem->exists($file)) {
                continue;
            }

            $source = $this->filesystem->read($file);
            // Area and nested entity namespaces can share a staged path.
            if (preg_match('/^\s*namespace\s+([^;{]+)[;{]/m', $source, $match) && trim($match[1]) !== $namespace) {
                continue;
            }
            $constants = [];
            foreach (explode("\n", $source) as $line) {
                if (preg_match('~^\s*(?:public|protected|private)?\s*const(?:\s+[\w\\\\|&?]+)?\s+[A-Z\d_]+\s*=.*;\s*(?://.*)?$~', $line) === 1) {
                    $constants[] = trim($line);
                }
            }
            return implode("\n    ", $constants);
        }

        return '';
    }

    /**
     * Extract string length from DB type (e.g. varchar(255) -> 255).
     *
     * @param string $type Database column type
     *
     * @return int|null Length or null if not applicable
     */
    protected function extractStringLength(string $type): ?int
    {
        if (preg_match('#\b(?:var)?char\s*\(\s*(\d+)\s*\)#i', $type, $m) === 1) {
            $n = (int)$m[1];
            return $n > 0 ? $n : null;
        }
        return null;
    }

    /**
     * Convert database type to PHP type.
     *
     * @param string $type Database column type
     *
     * @return string PHP type (int, float, string, mixed)
     */
    protected function dbTypeToPhpType(string $type): string
    {
        if (preg_match('#^(TINYINT|SMALLINT|MEDIUMINT|INT|BIGINT)#i', $type)) {
            return 'int';
        } elseif (preg_match('#^(CHAR|VARCHAR|BINARY|VARBINARY|BLOB|TEXT|ENUM|SET)#i', $type)) {
            return 'string';
        } elseif (preg_match('#^(TINYBLOB|BLOB|MEDIUMBLOB|LONGBLOB)#i', $type)) {
            return 'string';
        } elseif (preg_match('#^(TINYTEXT|TEXT|MEDIUMTEXT|LONGTEXT)#i', $type)) {
            return 'string';
        } elseif (preg_match('#^(DECIMAL|NUMERIC|DOUBLE|FLOAT)#i', $type)) {
            return 'float';
        } elseif (preg_match('#^(DATE|TIME|DATETIME|TIMESTAMP)#i', $type)) {
            return 'string';
        } else {
            return 'mixed';
        }
    }
}
