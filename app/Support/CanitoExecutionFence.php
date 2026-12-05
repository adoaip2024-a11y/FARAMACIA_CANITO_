<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Connection;
use RuntimeException;

/** Fail-closed maintenance barrier; this class never changes server settings or accounts. */
final class CanitoExecutionFence
{
    public static function exclusive(Closure $operation, ?string $path = null): mixed
    {
        $handle = @fopen($path ?? storage_path('framework/canito-adequacy.lock'), 'c+');
        if ($handle === false) {
            throw new RuntimeException('No se pudo abrir la exclusión de ejecutores.');
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('Ya existe otro ejecutor de adecuación.');
        }
        try {
            return $operation();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function assertIsolation(Connection $connection): int
    {
        $server = $connection->selectOne(
            'SELECT CURRENT_USER() AS account, CURRENT_ROLE() AS active_role, CONNECTION_ID() AS connection_id, '
            .'@@GLOBAL.read_only AS read_only, @@GLOBAL.event_scheduler AS event_scheduler, '
            .'@@GLOBAL.skip_grant_tables AS skip_grants, @@SESSION.max_user_connections AS session_limit'
        );
        if ((int) $server->read_only !== 1 || (int) $server->skip_grants !== 0
            || ! in_array(strtoupper($server->event_scheduler), ['OFF', 'DISABLED'], true)
            || ! in_array($server->active_role, [null, '', 'NONE'], true)
            || (int) $server->session_limit !== 1) {
            throw new RuntimeException('MariaDB no está en una ventana exclusiva: revise read_only, eventos, roles y límite de conexiones.');
        }

        $accounts = $connection->select(CanitoRehearsal::enabled()
            ? 'SELECT * FROM mysql.canito_fence_accounts'
            : (
                'SELECT g.User AS username, g.Host AS host, u.is_role AS is_role, u.max_user_connections AS connection_limit, '
                ."JSON_UNQUOTE(JSON_EXTRACT(g.Priv, '$.account_locked')) AS locked, "
                ."((CAST(JSON_EXTRACT(g.Priv, '$.access') AS UNSIGNED) & 4295000064) <> 0) AS unlimited "
                .'FROM mysql.global_priv g JOIN mysql.user u ON u.User=g.User AND u.Host=g.Host'
            ));
        if (CanitoRehearsal::enabled()) {
            CanitoRehearsal::assertAccountMetadata($accounts, $connection->select('SELECT * FROM mysql.canito_fence_grants'));
        }
        $executor = null;
        foreach ($accounts as $account) {
            if ($account->is_role === 'Y') {
                if ((int) $account->unlimited !== 0) {
                    throw new RuntimeException('Existe un rol capaz de eludir el límite de conexiones.');
                }

                continue;
            }
            if ($account->username.'@'.$account->host === $server->account) {
                if ($executor !== null || $account->username === '' || (int) $account->connection_limit !== 1
                    || (int) $account->unlimited !== 0 || in_array((string) $account->locked, ['true', '1'], true)) {
                    throw new RuntimeException('La cuenta ejecutora debe ser dedicada, sin SUPER ni CONNECTION ADMIN y limitada a una conexión.');
                }
                $executor = $account;
            } elseif (! in_array((string) $account->locked, ['true', '1'], true)) {
                throw new RuntimeException('Existen cuentas externas de acceso sin bloquear.');
            }
        }
        if ($executor === null) {
            throw new RuntimeException('No se pudo acreditar la cuenta ejecutora.');
        }
        $grantee = "'".str_replace("'", "''", $executor->username)."'@'".str_replace("'", "''", $executor->host)."'";
        $privileges = $connection->select(
            'SELECT PRIVILEGE_TYPE AS privilege, IS_GRANTABLE AS grantable FROM information_schema.USER_PRIVILEGES WHERE GRANTEE=?',
            [$grantee]
        );
        $names = [];
        foreach ($privileges as $privilege) {
            $name = str_replace(' ', '_', strtoupper($privilege->privilege));
            if (! in_array($name, ['USAGE', 'PROCESS', 'READ_ONLY_ADMIN', 'REPLICA_MONITOR', 'SLAVE_MONITOR', 'CREATE_USER'], true) || $privilege->grantable !== 'NO') {
                throw new RuntimeException('La cuenta ejecutora tiene privilegios globales ajenos al perfil de mantenimiento.');
            }
            $names[] = $name;
        }
        if (! in_array('PROCESS', $names, true) || ! in_array('READ_ONLY_ADMIN', $names, true)
            || array_intersect(['REPLICA_MONITOR', 'SLAVE_MONITOR'], $names) === []) {
            throw new RuntimeException('Se requieren PROCESS, READ ONLY ADMIN y REPLICA MONITOR para acreditar la ventana exclusiva.');
        }

        $roleMappings = $connection->selectOne(
            'SELECT COUNT(*) AS n FROM mysql.roles_mapping WHERE User=? AND Host=?',
            [$executor->username, $executor->host]
        );
        if ((int) $roleMappings->n !== 0) {
            throw new RuntimeException('La cuenta ejecutora no debe heredar roles.');
        }
        if ($connection->select('SELECT ID AS id FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID()') !== []) {
            throw new RuntimeException('Persisten sesiones externas, incluidas conexiones inactivas o hilos de réplica.');
        }
        $transactions = $connection->selectOne(
            'SELECT COUNT(*) AS n FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id<>CONNECTION_ID()'
        );
        if ((int) $transactions->n !== 0 || $connection->select('XA RECOVER') !== []) {
            throw new RuntimeException('Persisten transacciones externas o preparadas.');
        }
        $replicas = $connection->select('SHOW ALL SLAVES STATUS');
        foreach ($replicas as $replica) {
            if (($replica->Slave_SQL_Running ?? '') !== 'No' || ($replica->Slave_IO_Running ?? '') !== 'No') {
                throw new RuntimeException('La replicación debe estar detenida.');
            }
        }
        $wsrep = $connection->select(
            "SELECT VARIABLE_VALUE AS value FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME='WSREP_ON'"
        );
        if ($wsrep !== [] && ! in_array(strtoupper((string) $wsrep[0]->value), ['OFF', '0'], true)) {
            throw new RuntimeException('La adecuación no admite escritores Galera.');
        }
        $routines = $connection->selectOne(
            'SELECT (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()) '
            .'+ (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()) AS n'
        );
        if ((int) $routines->n !== 0) {
            throw new RuntimeException('Hay disparadores o rutinas no incluidos en la auditoría.');
        }

        return (int) $server->connection_id;
    }

    public static function protectWrites(Connection $connection, int $id): Closure
    {
        $active = true;
        $checking = false;
        $connection->beforeExecuting(static function (string $query) use ($connection, $id, &$active, &$checking): void {
            if (! $active || $checking || preg_match('/^\s*(?:SELECT|SHOW|XA\s+RECOVER)\b/i', $query)) {
                return;
            }
            $checking = true;
            try {
                if (self::assertIsolation($connection) !== $id) {
                    throw new RuntimeException('Cambió la conexión exclusiva; no se permite continuar.');
                }
            } finally {
                $checking = false;
            }
        });

        return static function () use (&$active): void {
            $active = false;
        };
    }
}
