GRANT SELECT, INSERT, UPDATE, CREATE, ALTER, DROP
ON `farmacia\_verificacion\_20261109\_164129`.*
TO 'canito_ensayo'@'127.0.0.1';

GRANT PROCESS, READ_ONLY ADMIN, REPLICA MONITOR
ON *.* TO 'canito_ensayo'@'127.0.0.1';

GRANT SELECT (User, Host, Db) ON mysql.db
TO 'canito_ensayo'@'127.0.0.1';

GRANT SELECT ON mysql.canito_fence_accounts
TO 'canito_ensayo'@'127.0.0.1';

GRANT SELECT ON mysql.canito_fence_grants
TO 'canito_ensayo'@'127.0.0.1';

GRANT SELECT (User, Host) ON mysql.roles_mapping
TO 'canito_ensayo'@'127.0.0.1';
