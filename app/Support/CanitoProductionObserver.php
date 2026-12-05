<?php

namespace App\Support;

use PDO;
use RuntimeException;

/** Read-only administrative observer. No authentication material is returned. */
final class CanitoProductionObserver
{
    public function __construct(private PDO $pdo) {}

    /** @return list<array<string, mixed>> */
    private function read(string $sql): array
    {
        if (! preg_match('/^(SELECT|SHOW) /D', $sql) || str_contains($sql, ';')) {
            throw new RuntimeException('El observador solo admite consultas de metadatos.');
        }

        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    public function inspect(): array
    {
        $identity = $this->read(CanitoProduction::IDENTITY_SQL)[0];
        CanitoProduction::assertIdentity($identity, false);

        return [
            'identity' => $identity, 'observer_id' => (int) $identity['connection_id'],
            'accounts' => $this->read("SELECT User, Host, CONCAT(QUOTE(User), '@', QUOTE(Host)) AS grantee, is_role, max_user_connections, COALESCE(JSON_VALUE(Priv, '$.account_locked'), 'false') AS locked FROM mysql.user JOIN mysql.global_priv USING (User, Host)"),
            'global_grants' => $this->read('SELECT GRANTEE, PRIVILEGE_TYPE, IS_GRANTABLE FROM information_schema.USER_PRIVILEGES'),
            'schema_grants' => $this->read('SELECT GRANTEE, TABLE_SCHEMA, PRIVILEGE_TYPE, IS_GRANTABLE FROM information_schema.SCHEMA_PRIVILEGES'),
            'table_grants' => $this->read('SELECT User, Host, Db, Table_name, Table_priv AS privileges FROM mysql.tables_priv'),
            'column_grants' => $this->read('SELECT User, Host, Db, Column_priv AS privileges FROM mysql.columns_priv'),
            'routine_grants' => $this->read('SELECT User, Host, Db, Proc_priv AS privileges FROM mysql.procs_priv'),
            'roles' => $this->read('SELECT User, Host, Role FROM mysql.roles_mapping'),
            'proxies' => $this->read('SELECT User, Host, Proxied_user, Proxied_host FROM mysql.proxies_priv'),
            'sessions' => $this->read('SELECT ID, USER, HOST, DB, COMMAND FROM information_schema.PROCESSLIST'),
            'transactions' => $this->read('SELECT trx_mysql_thread_id AS id FROM information_schema.INNODB_TRX'),
            'security_flags' => $this->read("SELECT VARIABLE_NAME, VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME IN ('SKIP_GRANT_TABLES', 'EVENT_SCHEDULER', 'WSREP_ON') ORDER BY VARIABLE_NAME"),
            'replication_channels' => array_map(static fn (array $channel): array => array_intersect_key($channel, array_flip(['Connection_name', 'Slave_IO_Running', 'Slave_SQL_Running'])), $this->read('SHOW ALL SLAVES STATUS')),
            'system_user_view' => $this->read("SELECT TABLE_NAME, DEFINER, SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_SCHEMA = 'mysql' AND TABLE_NAME = 'user'"),
            'cross_schema_fks' => $this->read("SELECT TABLE_SCHEMA, TABLE_NAME, REFERENCED_TABLE_SCHEMA FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA IS NOT NULL AND TABLE_SCHEMA <> REFERENCED_TABLE_SCHEMA AND (TABLE_SCHEMA = 'farmacia' OR REFERENCED_TABLE_SCHEMA = 'farmacia')"),
            'target_objects' => $this->read("SELECT 'TRIGGER' AS kind, TRIGGER_NAME AS name FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'farmacia' UNION ALL SELECT 'ROUTINE', ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'farmacia' UNION ALL SELECT 'EVENT', EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA = 'farmacia' UNION ALL SELECT 'VIEW', TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = 'farmacia'"),
            'external_executable_objects' => $this->read("SELECT 'TRIGGER' AS kind, TRIGGER_SCHEMA AS db, TRIGGER_NAME AS name FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA NOT IN ('farmacia', 'mysql', 'sys') UNION ALL SELECT 'ROUTINE', ROUTINE_SCHEMA, ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA NOT IN ('farmacia', 'mysql', 'sys') UNION ALL SELECT 'EVENT', EVENT_SCHEMA, EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA NOT IN ('farmacia', 'mysql', 'sys') UNION ALL SELECT 'VIEW', TABLE_SCHEMA, TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA NOT IN ('farmacia', 'mysql', 'sys', 'information_schema', 'performance_schema')"),
        ];
    }

    public static function schemaMatches(string $pattern, string $database = 'farmacia'): bool
    {
        $regex = '';
        $escaped = false;
        foreach (str_split($pattern) as $character) {
            if ($escaped) {
                $regex .= preg_quote($character, '/');
                $escaped = false;
            } elseif ($character === '\\') {
                $escaped = true;
            } else {
                $regex .= match ($character) {
                    '%' => '.*', '_' => '.', default => preg_quote($character, '/'),
                };
            }
        }

        return ! $escaped && preg_match('/^'.$regex.'$/iD', $database) === 1;
    }

    /** No global maintenance changes. Shared administrative writers cause a refusal. */
    public static function assertIsolation(array $report, int $workerId): void
    {
        CanitoProduction::assertIdentity($report['identity'], false);
        $flags = array_column($report['security_flags'], 'VARIABLE_VALUE', 'VARIABLE_NAME');
        if (! in_array($flags['SKIP_GRANT_TABLES'] ?? null, ['OFF', '0'], true)
            || ($flags['EVENT_SCHEDULER'] ?? null) !== 'OFF'
            || ! in_array($flags['WSREP_ON'] ?? 'OFF', ['OFF', '0'], true)
            || $report['replication_channels'] !== []) {
            throw new RuntimeException('Controles de acceso, eventos o replicación requieren revisión sin cambios globales.');
        }
        if ($report['cross_schema_fks'] !== [] || $report['target_objects'] !== []
            || $report['external_executable_objects'] !== []) {
            throw new RuntimeException('Dependencias u objetos ejecutables requieren revisión específica.');
        }
        $systemAccount = self::assertSystemAccount($report);
        $dangerousUsers = $systemAccount ? ['PUBLIC', 'mariadb.sys'] : ['PUBLIC'];
        $dedicated = [];
        $recovery = false;
        $grantees = [];
        $accountPairs = [];
        foreach ($report['accounts'] as $account) {
            $name = $account['User'];
            $grantees[$account['grantee']] = $name;
            $accountPairs[] = [$name, $account['Host']];
            $global = array_filter($report['global_grants'], static fn (array $grant): bool => $grant['GRANTEE'] === $account['grantee'] && $grant['PRIVILEGE_TYPE'] !== 'USAGE');
            if (in_array($name, ['canito_adecuacion', 'canito_app_farmacia'], true)) {
                if ($account['Host'] !== '127.0.0.1' || $global !== [] || $account['is_role'] !== 'N') {
                    throw new RuntimeException('Cuenta dedicada con privilegios globales, host alternativo o rol.');
                }
                $dedicated[$name] = $account;
            }
            if ($global !== []) {
                $dangerousUsers[] = $name;
                if ($name !== 'root' && ! self::locked($account)) {
                    throw new RuntimeException('Otra cuenta global habilitada impide acreditar el aislamiento.');
                }
            }
            if ($name === 'root' && $account['Host'] === 'localhost' && ! self::locked($account)) {
                $recovery = array_diff(['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER'], array_column($global, 'PRIVILEGE_TYPE')) === [];
            }
        }
        foreach ($report['global_grants'] as $grant) {
            if (! isset($grantees[$grant['GRANTEE']])) {
                throw new RuntimeException('Concesión global de principal no identificado.');
            }
        }
        if (! $recovery || count($dedicated) !== 2 || self::locked($dedicated['canito_adecuacion'])
            || self::locked($dedicated['canito_app_farmacia']) || (int) $dedicated['canito_adecuacion']['max_user_connections'] !== 1) {
            throw new RuntimeException('Falta ejecutor limitado, aplicación segregada o recuperación administrativa.');
        }
        $grants = [];
        foreach ($report['schema_grants'] as $grant) {
            $name = $grantees[$grant['GRANTEE']] ?? null;
            if ($name === null) {
                throw new RuntimeException('Principal de concesión no identificado.');
            }
            if (isset($dedicated[$name])) {
                if ($grant['TABLE_SCHEMA'] !== 'farmacia' || $grant['IS_GRANTABLE'] !== 'NO') {
                    throw new RuntimeException('Concesión dedicada fuera del esquema exacto o delegable.');
                }
                $grants[$name][] = $grant['PRIVILEGE_TYPE'];
            }
            if (self::schemaMatches($grant['TABLE_SCHEMA'])) {
                $dangerousUsers[] = $name;
                if (! in_array($name, ['root', 'canito_adecuacion', 'canito_app_farmacia'], true)) {
                    throw new RuntimeException('Otro principal tiene acceso a farmacia.');
                }
            }
            if ($name !== 'root' && self::schemaMatches($grant['TABLE_SCHEMA'], 'mysql')
                && ! in_array($grant['PRIVILEGE_TYPE'], ['SELECT', 'SHOW VIEW'], true)) {
                throw new RuntimeException('Otro principal puede modificar los metadatos de seguridad.');
            }
        }
        foreach ($grants as &$privileges) {
            sort($privileges, SORT_STRING);
        }
        unset($privileges);
        if (($grants['canito_adecuacion'] ?? []) !== ['ALTER', 'CREATE', 'DROP', 'INSERT', 'SELECT', 'UPDATE']
            || ($grants['canito_app_farmacia'] ?? []) !== ['SELECT']) {
            throw new RuntimeException('Permisos del ejecutor o suspensión de escrituras diferentes de los aprobados.');
        }
        foreach (['table_grants', 'column_grants', 'routine_grants'] as $kind) {
            foreach ($report[$kind] as $grant) {
                if ($systemAccount && $kind === 'table_grants' && $grant['User'] === 'mariadb.sys' && $grant['Host'] === 'localhost') {
                    continue;
                }
                if (in_array($grant['User'], ['canito_adecuacion', 'canito_app_farmacia', 'PUBLIC'], true)
                    || self::schemaMatches($grant['Db'])
                    || ($grant['User'] !== 'root' && self::schemaMatches($grant['Db'], 'mysql')
                        && preg_match('/insert|update|delete|create|alter|drop|grant|execute/i', $grant['privileges']))) {
                    throw new RuntimeException('Concesión granular no aprobada.');
                }
            }
        }
        $sensitiveUsers = array_merge($dangerousUsers, ['canito_adecuacion', 'canito_app_farmacia']);
        foreach ($report['roles'] as $role) {
            if (in_array($role['User'], $sensitiveUsers, true) || in_array($role['Role'], $sensitiveUsers, true)) {
                throw new RuntimeException('Herencia relevante de roles sin resolver.');
            }
        }
        foreach ($report['proxies'] as $proxy) {
            if (! in_array([$proxy['Proxied_user'], $proxy['Proxied_host']], $accountPairs, true)) {
                continue;
            }
            if (in_array($proxy['User'], $sensitiveUsers, true) || in_array($proxy['Proxied_user'], $sensitiveUsers, true)) {
                throw new RuntimeException('PROXY relevante sin resolver; no se revoca automáticamente.');
            }
        }
        $allowedIds = [$workerId, (int) $report['observer_id']];
        $safeIds = $allowedIds;
        foreach ($report['sessions'] as $session) {
            if (in_array((int) $session['ID'], $allowedIds, true)) {
                continue;
            }
            if (! in_array($session['USER'], array_column($report['accounts'], 'User'), true)) {
                throw new RuntimeException('Una sesión no puede atribuirse a una cuenta auditada.');
            }
            if ($session['DB'] === 'farmacia' || in_array($session['USER'], $sensitiveUsers, true)) {
                throw new RuntimeException('Existe otra sesión administrativa o escritor potencial de farmacia.');
            }
            $safeIds[] = (int) $session['ID'];
        }
        foreach ($report['transactions'] as $transaction) {
            if (! in_array((int) $transaction['id'], $safeIds, true)) {
                throw new RuntimeException('Transacción no atribuible a una conexión aislada.');
            }
        }
    }

    private static function locked(array $account): bool
    {
        return in_array($account['locked'], [true, 1, '1', 'true'], true);
    }

    /** Accept only the pinned, locked built-in definer, never a login or an inherited privilege. */
    private static function assertSystemAccount(array $report): bool
    {
        $accounts = array_values(array_filter($report['accounts'], static fn (array $account): bool => $account['User'] === 'mariadb.sys'));
        if ($accounts === []) {
            return false;
        }
        $account = $accounts[0];
        $grants = array_values(array_filter($report['table_grants'], static fn (array $grant): bool => $grant['User'] === 'mariadb.sys'));
        $privileges = isset($grants[0]['privileges']) ? explode(',', strtolower($grants[0]['privileges'])) : [];
        sort($privileges, SORT_STRING);
        if (count($accounts) !== 1 || $account['Host'] !== 'localhost' || ! self::locked($account)
            || $account['is_role'] !== 'N' || (int) $account['max_user_connections'] !== 0
            || count($grants) !== 1 || $grants[0]['Host'] !== 'localhost' || $grants[0]['Db'] !== 'mysql'
            || ($grants[0]['Table_name'] ?? null) !== 'global_priv' || $privileges !== ['delete', 'select']
            || ($report['system_user_view'] ?? []) !== [['TABLE_NAME' => 'user', 'DEFINER' => 'mariadb.sys@localhost', 'SECURITY_TYPE' => 'DEFINER']]) {
            throw new RuntimeException('La cuenta interna de MariaDB difiere de su definición bloqueada y auditada.');
        }
        foreach ($report['global_grants'] as $grant) {
            if ($grant['GRANTEE'] === $account['grantee'] && ($grant['PRIVILEGE_TYPE'] !== 'USAGE' || $grant['IS_GRANTABLE'] !== 'NO')) {
                throw new RuntimeException('La cuenta interna tiene privilegios globales adicionales.');
            }
        }
        foreach ($report['schema_grants'] as $grant) {
            if ($grant['GRANTEE'] === $account['grantee']) {
                throw new RuntimeException('La cuenta interna tiene una concesión de esquema adicional.');
            }
        }
        foreach (array_merge($report['column_grants'], $report['routine_grants']) as $grant) {
            if ($grant['User'] === 'mariadb.sys') {
                throw new RuntimeException('La cuenta interna tiene una concesión granular adicional.');
            }
        }

        return true;
    }
}
