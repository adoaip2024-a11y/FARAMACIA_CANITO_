<?php

namespace App\Support;

use App\Models\User;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Infrastructure for the audited, existing farmacia database; not a domain model.
 */
final class CanitoSchemaAdequacy
{
    private const NEW_COLUMNS = [
        'producto' => ['requiere_vencimiento'],
        'unidad_comercial' => ['es_unidad_base', 'cod_barra', 'id_unidad_fraccionamiento', 'producto_base_unico'],
        'lote' => ['id_producto'],
        'detalle_ingreso' => ['id_unidad_comercial'],
        'detalle_egreso' => ['id_unidad_comercial'],
    ];

    private const CATALOG_NULLABLE = [
        'empleado' => ['paterno', 'materno', 'telefono', 'direccion'],
        'rol' => ['descripcion'],
        'cliente' => ['apellido', 'ci', 'telefono', 'direccion'],
        'proveedor' => ['razon_social', 'nit', 'telefono', 'correo', 'direccion'],
        'categoria' => ['descripcion'],
        'forma_farmaceutica' => ['descripcion'],
        'estante' => ['descripcion'],
        'fila' => ['descripcion'],
        'posicion' => ['descripcion'],
        'producto' => ['descripcion'],
    ];

    private const OPERATION_NULLABLE = [
        'unidad_comercial' => ['descripcion', 'precio_venta'],
        'lote' => ['fecha_fabricacion', 'fecha_vencimiento', 'id_detalle_compra'],
        'detalle_pago' => ['referencia_pago'],
        'nota_ingreso' => ['observacion'],
        'nota_egreso' => ['observacion'],
    ];

    private const LEGACY_NAMES = [
        'detalle_venta' => 'detalle-venta',
        'detalle_venta_lote' => 'detalle_venta-lote',
    ];

    private const NEW_FOREIGN_KEYS = [
        'fk_uc_fraccionamiento', 'fk_lote_producto',
        'fk_di_unidad_comercial', 'fk_de_unidad_comercial',
    ];

    /** @return array<string, mixed> */
    public static function definition(): array
    {
        static $definition;

        return $definition ??= require database_path('canito_schema.php');
    }

    public static function run(string $migrationFile, Closure $operation, Closure $verification): void
    {
        if (CanitoProduction::enabled()) {
            CanitoProduction::run($migrationFile, $operation, $verification);

            return;
        }

        $evidence = self::verifyBackupEvidence((string) getenv('CANITO_BACKUP_EVIDENCE'), 'farmacia');
        if (CanitoRehearsal::enabled()) {
            CanitoRehearsal::assertConfiguredTarget();
            CanitoRehearsal::assertEvidence($evidence);
        }
        CanitoExecutionFence::exclusive(static function () use ($migrationFile, $operation, $verification, $evidence): void {
            if (! app()->isDownForMaintenance()) {
                throw new RuntimeException('Se requiere mantenimiento y detener todos los escritores antes de la adecuación.');
            }
            $connection = DB::connection();
            if (CanitoRehearsal::enabled()) {
                CanitoRehearsal::assertConfiguredTarget();
            }
            $connection->setReconnector(static function (): never {
                throw new RuntimeException('Se perdió la conexión exclusiva: no se permite reconectar ni reintentar DDL automáticamente.');
            });
            $connection->setReadPdo($connection->getPdo());
            self::assertDatabase();
            $id = CanitoExecutionFence::assertIsolation($connection);
            $releaseWriteGuard = CanitoExecutionFence::protectWrites($connection, $id);
            $releaseTargetGuard = CanitoRehearsal::enabled() ? CanitoRehearsal::protectTarget($connection) : static function (): void {};
            try {
                $position = self::assertPreviousStages(pathinfo($migrationFile, PATHINFO_FILENAME));
                self::assertKnownSchema();
                self::assertAuditedData();
                self::assertBaselineForeignKeys();
                self::verifyCompletedStages($position);
                self::assertLoginNormalization();
                $before = self::protectedFingerprints();
                foreach ($before as $table => $fingerprint) {
                    if (! hash_equals($evidence['protected_rows_sha256'][$table], $fingerprint)) {
                        throw new RuntimeException("Los datos protegidos de {$table} difieren del respaldo verificado.");
                    }
                }
                if (CanitoExecutionFence::assertIsolation($connection) !== $id) {
                    throw new RuntimeException('Cambió la conexión exclusiva antes de la operación.');
                }
                $operation();
                $verification();
                self::assertKnownSchema();
                self::assertAuditedData();
                self::assertBaselineForeignKeys();
                if ($before !== self::protectedFingerprints()) {
                    throw new RuntimeException('Cambió un dato protegido; revise la recuperación antes de continuar.');
                }
            } finally {
                $releaseWriteGuard();
                $releaseTargetGuard();
            }
        });
    }

    /** Read-only physical checks shared by the production adapter; no fence is bypassed here. */
    public static function verifyProductionState(int $completed): void
    {
        if (! CanitoProduction::enabled() || $completed < 0 || $completed > 12) {
            throw new RuntimeException('Contexto de producción inválido.');
        }
        self::assertDatabase();
        self::assertKnownSchema();
        self::assertAuditedData();
        self::assertBaselineForeignKeys();
        self::assertLoginNormalization();
        if ($completed === 12) {
            self::verifyFinalSchema(28);
        } else {
            self::verifyCompletedStages($completed);
        }
    }

    /**
     * Evidence is supplied in the process environment, never written to .env.
     * A successful restore must be verified by an operator outside production.
     *
     * @return array<string, mixed>
     */
    public static function verifyBackupEvidence(string $manifestPath, string $database): array
    {
        if ($manifestPath === '' || ! is_file($manifestPath)) {
            throw new RuntimeException('Falta CANITO_BACKUP_EVIDENCE: se exige un respaldo con restauración verificada.');
        }

        $evidence = json_decode((string) file_get_contents($manifestPath), true);

        if (! is_array($evidence)
            || ($evidence['database'] ?? null) !== $database
            || ($evidence['restore_verified'] ?? false) !== true
            || ($evidence['writers_stopped'] ?? false) !== true
            || ! is_string($evidence['verified_by'] ?? null)
            || trim($evidence['verified_by']) === ''
            || ! is_string($evidence['restored_database'] ?? null)
            || trim($evidence['restored_database']) === ''
            || strtolower(trim($evidence['restored_database'])) === strtolower($database)) {
            throw new RuntimeException('La evidencia no acredita respaldo, restauración separada y suspensión de escrituras.');
        }

        foreach (['backup', 'restore_report'] as $kind) {
            $file = $evidence[$kind.'_file'] ?? null;
            $digest = $evidence[$kind.'_sha256'] ?? null;

            if (! is_string($file) || ! preg_match('~^(?:[A-Za-z]:[\\\\/]|/)~', $file)
                || ! is_file($file) || filesize($file) === 0
                || ! is_string($digest) || ! preg_match('/^[a-f0-9]{64}$/iD', $digest)
                || ! hash_equals(strtolower($digest), (string) hash_file('sha256', $file))) {
                throw new RuntimeException('El respaldo o informe de restauración falta, está vacío o no coincide con su SHA-256.');
            }
        }

        if (realpath($evidence['backup_file']) === realpath($evidence['restore_report_file'])) {
            throw new RuntimeException('El informe de restauración debe ser un archivo distinto del respaldo.');
        }

        foreach (['empleado', 'rol', 'usuario'] as $table) {
            $fingerprint = $evidence['protected_rows_sha256'][$table] ?? null;

            if (! is_string($fingerprint) || ! preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) {
                throw new RuntimeException('Faltan las huellas de los registros protegidos del respaldo.');
            }
        }

        $verifiedAt = self::parseBackupTimestamp($evidence['verified_at'] ?? null);

        if (! isset($evidence['verified_at']) || $evidence['verified_at'] === ''
            || $verifiedAt->getTimestamp() < filemtime($evidence['backup_file'])
            || $verifiedAt->getTimestamp() > time() + 300) {
            throw new RuntimeException('La restauración debe haberse verificado después de generar el respaldo.');
        }

        return $evidence;
    }

    public static function parseBackupTimestamp(mixed $value): DateTimeImmutable
    {
        if (! is_string($value)
            || ! preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $value, $parts)) {
            throw new RuntimeException('La fecha del respaldo debe ser ISO 8601 con zona horaria explícita.');
        }
        $zone = $parts[3] === 'Z' ? '+00:00' : $parts[3];
        if (substr($zone, 1, 2) === '14' && substr($zone, 4, 2) !== '00') {
            throw new RuntimeException('Desplazamiento horario ISO 8601 inválido.');
        }
        $normalized = $parts[1].'.'.str_pad($parts[2] ?? '', 6, '0').$zone;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $normalized);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
            || $date->format('Y-m-d\TH:i:s.uP') !== $normalized) {
            throw new RuntimeException('Fecha ISO 8601 inexistente o fuera de rango.');
        }

        return $date;
    }

    private static function assertDatabase(): void
    {
        $rehearsal = CanitoRehearsal::enabled();
        if ($rehearsal) {
            CanitoRehearsal::assertConfiguredTarget();
        }
        $connection = DB::connection();
        if ($rehearsal) {
            CanitoRehearsal::assertServer($connection);
        }

        if ($connection->getDriverName() !== 'mysql' || $connection->getTablePrefix() !== '') {
            throw new RuntimeException('La adecuación requiere la conexión MySQL sin prefijo auditada.');
        }

        $server = $connection->selectOne(
            'SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.foreign_key_checks AS fk_checks, '
            .'@@SESSION.check_constraint_checks AS ck_checks, @@SESSION.sql_mode AS sql_mode'
        );

        if ($server->db !== ($rehearsal ? CanitoRehearsal::DATABASE : 'farmacia')
            || ! str_starts_with($server->version, '10.11.')
            || ! str_contains($server->version, 'MariaDB')
            || (int) $server->fk_checks !== 1 || (int) $server->ck_checks !== 1
            || ! preg_match('/(?:^|,)STRICT_(?:TRANS|ALL)_TABLES(?:,|$)/', $server->sql_mode)) {
            throw new RuntimeException('La base, versión o controles de integridad difieren del entorno auditado.');
        }
    }

    private static function assertPreviousStages(string $stage): int
    {
        $definition = self::definition();
        $position = array_search($stage, $definition['stages'], true);

        if ($position === false) {
            throw new RuntimeException('Etapa de adecuación desconocida.');
        }

        $ran = DB::table('migrations')->pluck('migration')->all();
        $required = array_merge($definition['baseline_migrations'], array_slice($definition['stages'], 0, $position));

        if (array_diff($required, $ran) !== []
            || array_diff($ran, array_merge($definition['baseline_migrations'], $definition['stages'])) !== []) {
            throw new RuntimeException('El historial no coincide o faltan etapas previas. No modifique manualmente migrations.');
        }

        return $position;
    }

    /** @return list<array{method: string, arguments: list<int>}> */
    public static function prerequisiteChecks(int $position): array
    {
        if ($position < 0 || $position > 11) {
            throw new RuntimeException('Posición de etapa inválida.');
        }
        if ($position >= 9) {
            return [['method' => 'verifyFinalSchema', 'arguments' => [$position + 16]]];
        }
        $methods = ['verifySalesNames', 'verifyCatalogColumns', 'verifyOperationColumns', 'verifyAddedColumns',
            'verifyStates', 'verifyUniqueIndexes', 'verifyForeignKeys', 'verifyChecks'];

        return array_map(static fn (string $method): array => ['method' => $method, 'arguments' => []],
            array_slice($methods, 0, $position));
    }

    public static function verifyCompletedStages(int $position): void
    {
        foreach (self::prerequisiteChecks($position) as $check) {
            self::{$check['method']}(...$check['arguments']);
        }
    }

    private static function assertLoginNormalization(): void
    {
        $audit = User::auditLogins(DB::table('usuario')->select(['id_usuario', 'login'])->get());
        if ($audit['collisions'] !== [] || $audit['noncanonical_ids'] !== []) {
            throw new RuntimeException('Hay logins no canónicos o colisiones con el normalizador único; se requiere revisión sin actualizarlos automáticamente.');
        }
    }

    private static function actualTable(string $table): string
    {
        $legacy = self::LEGACY_NAMES[$table] ?? null;
        $currentExists = Schema::hasTable($table);
        $legacyExists = $legacy !== null && Schema::hasTable($legacy);

        if ($currentExists && $legacyExists) {
            throw new RuntimeException("Existen dos versiones de la tabla {$table}; se requiere revisión manual.");
        }

        return $legacyExists ? $legacy : $table;
    }

    /** @return array<string, object> */
    private static function columns(string $table): array
    {
        $rows = DB::select(
            'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, '
            .'COLLATION_NAME AS collation, EXTRA AS extra, GENERATION_EXPRESSION AS expression, COLUMN_DEFAULT AS default_value '
            .'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );

        $columns = [];

        foreach ($rows as $row) {
            $columns[$row->name] = $row;
        }

        return $columns;
    }

    private static function nativeType(string $type): string
    {
        return match ($type) {
            's' => 'varchar(255)', 'x' => 'text', 'm' => 'decimal(18,4)',
            'd' => 'date', 'dt' => 'datetime', 't' => 'time',
            'q', 'g' => 'bigint unsigned', 'i' => 'bigint', 'b' => 'tinyint',
            'v30' => 'varchar(30)', 'v100' => 'varchar(100)', 'v150' => 'varchar(150)',
            default => throw new RuntimeException('Tipo de columna no aprobado.'),
        };
    }

    /** @param array<string, mixed> $expected */
    private static function assertColumn(
        string $table,
        string $name,
        object $column,
        array $expected,
        bool $allowPreparation = false
    ): void {
        $type = preg_replace('/\b(bigint|tinyint)\(\d+\)/', '$1', strtolower($column->type));
        $nullable = $column->nullable === 'YES';

        if ($type !== self::nativeType($expected['type'])
            || ($nullable !== $expected['nullable'] && ! ($allowPreparation && $expected['nullable'] && ! $nullable))
            || ($expected['auto'] && ! str_contains($column->extra, 'auto_increment'))) {
            throw new RuntimeException("Definición inesperada en {$table}.{$name}; no se convertirá automáticamente.");
        }

        if (! property_exists($column, 'default_value') || ! array_key_exists('default', $expected)) {
            throw new RuntimeException("Falta comprobar el DEFAULT de {$table}.{$name}.");
        }
        $default = $column->default_value;
        if (is_string($default) && strtoupper(trim($default)) === 'NULL') {
            $default = null;
        }
        if ($default !== $expected['default']) {
            throw new RuntimeException("DEFAULT no aprobado en {$table}.{$name}.");
        }

        if (in_array($name, ['estado', 'tipo', 'clave_operacion', 'cod_barra'], true)) {
            $allowed = isset($expected['collation']) ? [$expected['collation']]
                : ($allowPreparation && $name === 'estado' ? ['utf8mb4_unicode_ci', 'utf8mb4_bin'] : ['utf8mb4_bin']);

            if (! in_array($column->collation, $allowed, true)) {
                throw new RuntimeException("Comparación inesperada en {$table}.{$name}.");
            }
        }

        if ($expected['type'] === 'g'
            && (! str_contains(strtolower($column->extra), 'stored generated')
                || self::canonicalSql($column->expression) !== self::canonicalSql(self::baseExpression()))) {
            throw new RuntimeException('producto_base_unico no tiene la expresión STORED aprobada.');
        }
    }

    private static function assertKnownSchema(): void
    {
        foreach (self::definition()['tables'] as $table => $definition) {
            $actual = self::actualTable($table);

            if (! Schema::hasTable($actual)) {
                if (in_array($table, ['existencia_presentacion', 'movimiento_presentacion', 'detalle_movimiento_presentacion'], true)) {
                    continue;
                }

                throw new RuntimeException("Falta la tabla existente {$table}.");
            }

            $columns = self::columns($actual);
            self::assertPrimaryKey($actual, [$definition['primary']]);

            foreach ($definition['columns'] as $name => $expected) {
                if (! isset($columns[$name]) && in_array($name, self::NEW_COLUMNS[$table] ?? [], true)) {
                    continue;
                }

                if (! isset($columns[$name])) {
                    throw new RuntimeException("Falta la columna existente {$table}.{$name}.");
                }

                self::assertColumn($table, $name, $columns[$name], $expected, true);
            }

            $extras = array_diff(array_keys($columns), array_keys($definition['columns']));
            $allowed = match ($table) {
                'usuario' => ['remember_token'],
                'producto' => ['cod_barra'],
                default => [],
            };

            foreach (self::definition()['retained_columns'][$table] ?? [] as $name => $expected) {
                if (! isset($columns[$name])) {
                    if ($expected['optional'] ?? false) {
                        continue;
                    }
                    throw new RuntimeException("Falta la columna conservada {$table}.{$name}.");
                }
                self::assertColumn($table, $name, $columns[$name], $expected);
            }
            if (array_diff($extras, $allowed) !== []) {
                throw new RuntimeException("Hay columnas no auditadas en {$table}.");
            }

            $engine = DB::selectOne(
                'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$actual]
            );

            if (($engine->engine ?? null) !== 'InnoDB') {
                throw new RuntimeException("La tabla {$table} debe conservar InnoDB.");
            }
        }
    }

    private static function assertAuditedData(): void
    {
        foreach (self::definition()['tables'] as $table => $definition) {
            $actual = self::actualTable($table);

            if (! Schema::hasTable($actual)) {
                continue;
            }

            $count = DB::table($actual)->count();

            if (in_array($table, ['empleado', 'rol', 'usuario'], true)) {
                if ($count !== 1 || ! in_array(DB::table($actual)->value('estado'), ['Activo', 'ACTIVO'], true)) {
                    throw new RuntimeException("Los registros de {$table} cambiaron respecto de la auditoría.");
                }

                if ($table === 'usuario'
                    && (! Schema::hasColumn('usuario', 'remember_token')
                        || DB::table('usuario')->whereNotNull('remember_token')->where('remember_token', '<>', '')->count() !== 1)) {
                    throw new RuntimeException('El remember_token existente debe conservar su columna y su contenido.');
                }
            } elseif ($count !== 0) {
                throw new RuntimeException("{$table} contiene datos nuevos: se requiere otra auditoría antes de continuar.");
            }
        }
    }

    /** @return array<string, string> */
    public static function protectedFingerprints(): array
    {
        $hashes = [];

        foreach (['empleado', 'rol', 'usuario'] as $table) {
            $row = (array) DB::table($table)->first();
            unset($row['estado']);
            ksort($row);
            $hashes[$table] = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
        }

        return $hashes;
    }

    private static function quote(string $name): string
    {
        if (! preg_match('/^[a-z_][a-z0-9_-]*$/D', $name)) {
            throw new RuntimeException('Identificador SQL no aprobado.');
        }

        return chr(96).$name.chr(96);
    }

    /** @return array<string, array<string, mixed>> */
    private static function foreignKeys(): array
    {
        $rows = DB::select(
            'SELECT k.TABLE_NAME AS source_table, k.CONSTRAINT_NAME AS name, k.COLUMN_NAME AS source_column, '
            .'k.REFERENCED_TABLE_NAME AS target_table, k.REFERENCED_COLUMN_NAME AS target_column, '
            .'r.DELETE_RULE AS delete_rule, r.UPDATE_RULE AS update_rule '
            .'FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
            .'ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME '
            .'AND r.TABLE_NAME=k.TABLE_NAME WHERE k.CONSTRAINT_SCHEMA=DATABASE() '
            .'ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION'
        );

        $keys = [];

        foreach ($rows as $row) {
            $key = $row->source_table.'.'.$row->name;
            $keys[$key] ??= [
                'source' => array_search($row->source_table, self::LEGACY_NAMES, true) ?: $row->source_table,
                'name' => $row->name,
                'columns' => [],
                'table' => array_search($row->target_table, self::LEGACY_NAMES, true) ?: $row->target_table,
                'references' => [], 'delete' => $row->delete_rule, 'update' => $row->update_rule,
            ];
            $keys[$key]['columns'][] = $row->source_column;
            $keys[$key]['references'][] = $row->target_column;
        }

        return $keys;
    }

    /** @param array<string, mixed> $expected */
    private static function matchingForeignKeys(string $table, array $expected): array
    {
        return array_values(array_filter(self::foreignKeys(), static fn (array $key): bool => $key['source'] === $table && $key['columns'] === $expected['columns']
            && $key['table'] === $expected['table'] && $key['references'] === $expected['references']
            && $key['delete'] === 'RESTRICT' && $key['update'] === 'RESTRICT'
        ));
    }

    private static function assertBaselineForeignKeys(): void
    {
        $tables = self::definition()['tables'];
        $keys = self::foreignKeys();

        foreach ($tables as $table => $definition) {
            foreach ($definition['foreign_keys'] as $name => $expected) {
                if (in_array($table, ['existencia_presentacion', 'movimiento_presentacion', 'detalle_movimiento_presentacion'], true)
                    || in_array($name, self::NEW_FOREIGN_KEYS, true)) {
                    continue;
                }

                $matches = array_filter($keys, static fn (array $key): bool => $key['source'] === $table && $key['columns'] === $expected['columns']
                    && $key['table'] === $expected['table'] && $key['references'] === $expected['references']
                    && $key['delete'] === 'RESTRICT' && $key['update'] === 'RESTRICT'
                );

                if (count($matches) !== 1) {
                    throw new RuntimeException("La relación existente {$table}.{$name} no se ha conservado.");
                }
            }
        }
    }

    public static function renameSalesTables(): void
    {
        $renames = [];

        foreach (self::LEGACY_NAMES as $table => $legacy) {
            self::actualTable($table);

            if (Schema::hasTable($legacy)) {
                $renames[] = self::quote($legacy).' TO '.self::quote($table);
            }
        }

        if ($renames !== []) {
            DB::statement('RENAME TABLE '.implode(', ', $renames));
        }
    }

    public static function verifySalesNames(): void
    {
        foreach (self::LEGACY_NAMES as $table => $legacy) {
            if (! Schema::hasTable($table) || Schema::hasTable($legacy)) {
                throw new RuntimeException("El renombrado de {$table} no terminó.");
            }
        }

        self::assertBaselineForeignKeys();
    }

    /** @param array{type: string, nullable: bool, auto: bool} $definition */
    private static function defineColumn(Blueprint $blueprint, string $name, array $definition, bool $change = false): void
    {
        $column = match ($definition['type']) {
            's' => $blueprint->string($name),
            'x' => $blueprint->text($name),
            'm' => $blueprint->decimal($name, 18, 4),
            'd' => $blueprint->date($name),
            'dt' => $blueprint->dateTime($name),
            't' => $blueprint->time($name),
            'q', 'g' => $blueprint->unsignedBigInteger($name),
            'i' => $blueprint->bigInteger($name),
            'b' => $blueprint->boolean($name),
            'v30' => $blueprint->string($name, 30),
            'v150' => $blueprint->string($name, 150),
            default => throw new RuntimeException('Tipo no aprobado.'),
        };

        $column->nullable($definition['nullable']);

        if (in_array($name, ['estado', 'tipo', 'clave_operacion', 'cod_barra'], true)) {
            $column->collation('utf8mb4_bin');
        }

        if ($definition['type'] === 'g') {
            $column->storedAs(self::baseExpression());
        }

        if ($change) {
            $column->change();
        }
    }

    private static function baseExpression(): string
    {
        return 'CASE WHEN `es_unidad_base` = 1 THEN `id_producto` ELSE NULL END';
    }

    private static function relaxColumns(array $mapping): void
    {
        foreach ($mapping as $table => $names) {
            $columns = self::columns($table);

            foreach ($names as $name) {
                if ($columns[$name]->nullable === 'NO') {
                    $definition = self::definition()['tables'][$table]['columns'][$name];
                    Schema::table($table, static fn (Blueprint $blueprint) => self::defineColumn($blueprint, $name, $definition, true));
                }
            }
        }
    }

    private static function verifyNullable(array $mapping): void
    {
        foreach ($mapping as $table => $names) {
            $columns = self::columns($table);

            foreach ($names as $name) {
                self::assertColumn($table, $name, $columns[$name], self::definition()['tables'][$table]['columns'][$name]);
            }
        }
    }

    public static function relaxCatalogColumns(): void
    {
        self::relaxColumns(self::CATALOG_NULLABLE);
    }

    public static function verifyCatalogColumns(): void
    {
        self::verifyNullable(self::CATALOG_NULLABLE);
    }

    public static function relaxOperationColumns(): void
    {
        self::relaxColumns(self::OPERATION_NULLABLE);
    }

    public static function verifyOperationColumns(): void
    {
        self::verifyNullable(self::OPERATION_NULLABLE);
    }

    public static function addApprovedColumns(): void
    {
        foreach (self::NEW_COLUMNS as $table => $names) {
            foreach ($names as $name) {
                if (! Schema::hasColumn($table, $name)) {
                    $definition = self::definition()['tables'][$table]['columns'][$name];
                    Schema::table($table, static fn (Blueprint $blueprint) => self::defineColumn($blueprint, $name, $definition));
                }
            }
        }
    }

    public static function verifyAddedColumns(): void
    {
        foreach (self::NEW_COLUMNS as $table => $names) {
            $columns = self::columns($table);

            foreach ($names as $name) {
                if (! isset($columns[$name])) {
                    throw new RuntimeException("Falta {$table}.{$name}.");
                }

                self::assertColumn($table, $name, $columns[$name], self::definition()['tables'][$table]['columns'][$name]);
            }
        }
    }

    public static function normalizeStates(): void
    {
        DB::transaction(static function (): void {
            foreach (['empleado', 'rol', 'usuario'] as $table) {
                DB::table($table)->whereRaw('BINARY `estado` = ?', ['Activo'])->update(['estado' => 'ACTIVO']);
            }
        });

        foreach (self::definition()['tables'] as $table => $definition) {
            if (! isset($definition['columns']['estado'])) {
                continue;
            }

            if (self::columns($table)['estado']->collation !== 'utf8mb4_bin') {
                DB::statement('ALTER TABLE '.self::quote($table)
                    .' MODIFY `estado` VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
            }
        }
    }

    public static function verifyStates(): void
    {
        foreach (self::definition()['tables'] as $table => $definition) {
            if (isset($definition['columns']['estado'])) {
                self::assertColumn($table, 'estado', self::columns($table)['estado'], $definition['columns']['estado']);
            }
        }

        foreach (['empleado', 'rol', 'usuario'] as $table) {
            if (DB::table($table)->value('estado') !== 'ACTIVO') {
                throw new RuntimeException("No terminó la normalización de {$table}.");
            }
        }
    }

    /** @return array<string, array{columns: list<string>, unique: bool, full: bool}> */
    private static function indexes(string $table): array
    {
        $rows = DB::select(
            'SELECT INDEX_NAME AS name, COLUMN_NAME AS col, NON_UNIQUE AS non_unique, SUB_PART AS prefix_length '
            .'FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table]
        );
        $indexes = [];

        foreach ($rows as $row) {
            $indexes[$row->name] ??= ['columns' => [], 'unique' => (int) $row->non_unique === 0, 'full' => true];
            $indexes[$row->name]['columns'][] = $row->col;
            $indexes[$row->name]['full'] = $indexes[$row->name]['full'] && $row->prefix_length === null;
        }

        return $indexes;
    }

    /** @param list<string> $expected */
    private static function assertPrimaryKey(string $table, array $expected): void
    {
        $primary = self::indexes($table)['PRIMARY'] ?? null;
        if ($primary === null || ! $primary['unique'] || ! $primary['full'] || $primary['columns'] !== $expected) {
            throw new RuntimeException("Clave primaria u orden de columnas incorrecto en {$table}.");
        }
    }

    private static function hasUnique(string $table, array $columns): bool
    {
        return count(array_filter(self::indexes($table), static fn (array $index): bool => $index['unique'] && $index['full'] && $index['columns'] === $columns
        )) > 0;
    }

    private static function ensureUniqueIndexes(array $tables): void
    {
        $missing = [];

        foreach ($tables as $table) {
            foreach (self::definition()['tables'][$table]['uniques'] as $name => $columns) {
                if (self::hasUnique($table, $columns)) {
                    continue;
                }

                if (isset(self::indexes($table)[$name])) {
                    throw new RuntimeException("El índice {$name} existe con otra definición.");
                }

                $quoted = array_map(self::quote(...), $columns);
                $where = implode(' AND ', array_map(static fn (string $column): string => $column.' IS NOT NULL', $quoted));
                $duplicate = DB::selectOne('SELECT 1 AS found FROM '.self::quote($table).' WHERE '.$where
                    .' GROUP BY '.implode(', ', $quoted).' HAVING COUNT(*) > 1 LIMIT 1');

                if ($duplicate !== null) {
                    throw new RuntimeException("Hay duplicados para {$table}.{$name}; no se alterarán.");
                }

                $missing[] = [$table, $name, $columns];
            }
        }

        foreach ($missing as [$table, $name, $columns]) {
            Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->unique($columns, $name));
        }
    }

    private static function ensureForeignKeys(array $tables): void
    {
        $missing = [];

        foreach ($tables as $table) {
            foreach (self::definition()['tables'][$table]['foreign_keys'] as $name => $expected) {
                $matches = self::matchingForeignKeys($table, $expected);

                if (count($matches) === 1) {
                    continue;
                }

                if (count($matches) > 1) {
                    throw new RuntimeException("La relación {$table}.{$name} está duplicada.");
                }

                foreach (self::foreignKeys() as $key) {
                    if ($key['name'] === $name || ($key['source'] === $table && $key['columns'] === $expected['columns'])) {
                        throw new RuntimeException("La relación {$table}.{$name} tiene una definición incompatible.");
                    }
                }

                $join = [];
                $notNull = [];

                foreach ($expected['columns'] as $position => $column) {
                    $join[] = 'c.'.self::quote($column).' = p.'.self::quote($expected['references'][$position]);
                    $notNull[] = 'c.'.self::quote($column).' IS NOT NULL';
                }

                $orphan = DB::selectOne('SELECT 1 AS found FROM '.self::quote($table).' c LEFT JOIN '
                    .self::quote($expected['table']).' p ON '.implode(' AND ', $join).' WHERE '
                    .implode(' AND ', $notNull).' AND p.'.self::quote($expected['references'][0]).' IS NULL LIMIT 1');

                if ($orphan !== null) {
                    throw new RuntimeException("Hay referencias incompatibles para {$table}.{$name}.");
                }

                $missing[] = [$table, $name, $expected];
            }
        }

        foreach ($missing as [$table, $name, $expected]) {
            Schema::table($table, static function (Blueprint $blueprint) use ($name, $expected): void {
                $blueprint->foreign($expected['columns'], $name)->references($expected['references'])
                    ->on($expected['table'])->restrictOnDelete()->restrictOnUpdate();
            });
        }
    }

    /** Compare parsed trees; grouping, precedence and literal case remain significant. */
    public static function canonicalSql(string $sql): string
    {
        return CanitoCheckExpression::canonical($sql);
    }

    /** @return array<string, string> */
    private static function checks(string $table): array
    {
        $rows = DB::select(
            'SELECT CONSTRAINT_NAME AS name, CHECK_CLAUSE AS expression FROM information_schema.CHECK_CONSTRAINTS '
            .'WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=?',
            [$table]
        );
        $checks = [];

        foreach ($rows as $row) {
            $checks[$row->name] = $row->expression;
        }

        return $checks;
    }

    private static function ensureChecks(array $tables): void
    {
        $statements = [];

        foreach ($tables as $table) {
            $existing = self::checks($table);
            $clauses = [];

            foreach (self::definition()['tables'][$table]['checks'] as $name => $condition) {
                if (isset($existing[$name])) {
                    if (self::canonicalSql($existing[$name]) !== self::canonicalSql($condition)) {
                        throw new RuntimeException("El CHECK {$name} existe con otra definición.");
                    }

                    continue;
                }

                if (DB::selectOne('SELECT 1 AS found FROM '.self::quote($table).' WHERE ('.$condition.') IS FALSE LIMIT 1') !== null) {
                    throw new RuntimeException("Existen datos incompatibles con {$name}.");
                }

                $clauses[] = 'ADD CONSTRAINT '.self::quote($name).' CHECK ('.$condition.')';
            }

            if ($clauses !== []) {
                $statements[] = 'ALTER TABLE '.self::quote($table).' '.implode(', ', $clauses);
            }
        }

        foreach ($statements as $statement) {
            DB::statement($statement);
        }
    }

    /** @return list<string> */
    private static function existingBusinessTables(): array
    {
        return array_slice(array_keys(self::definition()['tables']), 0, 25);
    }

    public static function addApprovedUniqueIndexes(): void
    {
        self::ensureUniqueIndexes(self::existingBusinessTables());
    }

    public static function verifyUniqueIndexes(): void
    {
        foreach (self::existingBusinessTables() as $table) {
            $actual = array_filter(self::indexes($table), static fn (array $index, string $name): bool => $name !== 'PRIMARY' && $index['unique'], ARRAY_FILTER_USE_BOTH);
            if (count($actual) !== count(self::definition()['tables'][$table]['uniques'])) {
                throw new RuntimeException("Cantidad de UNIQUE inesperada en {$table}.");
            }
            foreach (self::definition()['tables'][$table]['uniques'] as $name => $columns) {
                if (! self::hasUnique($table, $columns)) {
                    throw new RuntimeException("No se creó el UNIQUE {$name}.");
                }
            }
        }
    }

    public static function addApprovedForeignKeys(): void
    {
        self::ensureForeignKeys(self::existingBusinessTables());
    }

    public static function verifyForeignKeys(): void
    {
        foreach (self::existingBusinessTables() as $table) {
            $actual = array_filter(self::foreignKeys(), static fn (array $key): bool => $key['source'] === $table);
            if (count($actual) !== count(self::definition()['tables'][$table]['foreign_keys'])) {
                throw new RuntimeException("Cantidad de FK inesperada en {$table}.");
            }
            foreach (self::definition()['tables'][$table]['foreign_keys'] as $name => $expected) {
                if (count(self::matchingForeignKeys($table, $expected)) !== 1) {
                    throw new RuntimeException("No se verificó la FK {$name}.");
                }
            }
        }
    }

    public static function addApprovedChecks(): void
    {
        self::ensureChecks(self::existingBusinessTables());
    }

    public static function verifyChecks(): void
    {
        foreach (self::existingBusinessTables() as $table) {
            self::verifyTableConstraints($table);
        }
    }

    private static function verifyTableConstraints(string $table): void
    {
        $definition = self::definition()['tables'][$table];
        $checks = self::checks($table);

        if (count($checks) !== count($definition['checks'])) {
            throw new RuntimeException("Cantidad de CHECK inesperada en {$table}.");
        }

        foreach ($definition['checks'] as $name => $condition) {
            if (! isset($checks[$name]) || self::canonicalSql($checks[$name]) !== self::canonicalSql($condition)) {
                throw new RuntimeException("No se verificó el CHECK {$table}.{$name}.");
            }
        }

        $uniqueIndexes = array_filter(self::indexes($table), static fn (array $index, string $name): bool => $name !== 'PRIMARY' && $index['unique'], ARRAY_FILTER_USE_BOTH
        );

        if (count($uniqueIndexes) !== count($definition['uniques'])) {
            throw new RuntimeException("Cantidad de UNIQUE inesperada en {$table}.");
        }

        foreach ($definition['uniques'] as $name => $columns) {
            if (! self::hasUnique($table, $columns)) {
                throw new RuntimeException("No se verificó el UNIQUE {$table}.{$name}.");
            }
        }

        $foreignKeys = array_filter(self::foreignKeys(), static fn (array $key): bool => $key['source'] === $table);

        if (count($foreignKeys) !== count($definition['foreign_keys'])) {
            throw new RuntimeException("Cantidad de FK inesperada en {$table}.");
        }

        foreach ($definition['foreign_keys'] as $name => $expected) {
            if (count(self::matchingForeignKeys($table, $expected)) !== 1) {
                throw new RuntimeException("No se verificó la FK {$table}.{$name}.");
            }
        }
    }

    public static function retireProductBarcode(): void
    {
        if (DB::table('producto')->exists()) {
            throw new RuntimeException('Hay productos nuevos; se requiere un mapa explícito de códigos a presentaciones.');
        }

        self::assertColumn('unidad_comercial', 'cod_barra', self::columns('unidad_comercial')['cod_barra'],
            self::definition()['tables']['unidad_comercial']['columns']['cod_barra']);

        if (! self::hasUnique('unidad_comercial', ['cod_barra'])) {
            throw new RuntimeException('Falta la protección UNIQUE de los códigos de las presentaciones.');
        }

        if (Schema::hasColumn('producto', 'cod_barra')) {
            Schema::table('producto', static fn (Blueprint $table) => $table->dropColumn('cod_barra'));
        }
    }

    public static function verifyFinalSchema(int $tableCount = 25): void
    {
        self::verifySalesNames();
        self::verifyStates();

        foreach (array_slice(self::definition()['tables'], 0, $tableCount, true) as $table => $definition) {
            $columns = self::columns($table);
            self::assertPrimaryKey($table, [$definition['primary']]);
            $expectedNames = array_keys($definition['columns']);

            if ($table === 'usuario') {
                $expectedNames[] = 'remember_token';
            }

            if (array_diff(array_keys($columns), $expectedNames) !== []
                || array_diff($expectedNames, array_keys($columns)) !== []) {
                throw new RuntimeException("Columnas finales inesperadas en {$table}.");
            }

            foreach ($definition['columns'] as $name => $expected) {
                self::assertColumn($table, $name, $columns[$name], $expected);
            }

            self::verifyTableConstraints($table);
        }
    }

    public static function createApprovedTable(string $table): void
    {
        if (! in_array($table, ['existencia_presentacion', 'movimiento_presentacion', 'detalle_movimiento_presentacion'], true)) {
            throw new RuntimeException('Solo se pueden crear las tres tablas nuevas aprobadas.');
        }

        if (! Schema::hasTable($table)) {
            Schema::create($table, static function (Blueprint $blueprint) use ($table): void {
                $blueprint->engine = 'InnoDB';
                $blueprint->charset = 'utf8mb4';
                $blueprint->collation = 'utf8mb4_unicode_ci';
                self::defineApprovedColumns($blueprint, $table);
            });
        }

        self::ensureUniqueIndexes([$table]);
        self::ensureForeignKeys([$table]);
        self::ensureChecks([$table]);
    }

    /** Declare columns on a Blueprint without connecting or executing SQL. */
    public static function defineApprovedColumns(Blueprint $blueprint, string $table): void
    {
        $definition = self::definition()['tables'][$table] ?? throw new RuntimeException('Tabla no aprobada.');
        $blueprint->id($definition['primary']);

        foreach ($definition['columns'] as $name => $column) {
            if (! $column['auto']) {
                self::defineColumn($blueprint, $name, $column);
            }
        }
    }

    public static function refuseRollback(): never
    {
        throw new RuntimeException('Rollback automático deshabilitado: use el procedimiento de recuperación revisado y el respaldo verificado.');
    }
}
