-- Infrastructure only. Applied by the pinned administrative session on port 3316.
-- Never source this file on the XAMPP server.
REVOKE ALL PRIVILEGES, GRANT OPTION FROM PUBLIC;
CREATE USER 'canito_fence_owner'@'localhost' ACCOUNT LOCK;
GRANT SELECT (User, Host, Priv) ON mysql.global_priv TO 'canito_fence_owner'@'localhost';
GRANT SELECT (User, Host, is_role, max_user_connections) ON mysql.user TO 'canito_fence_owner'@'localhost';
GRANT SELECT (User, Host, Db, Select_priv, Insert_priv, Update_priv, Delete_priv, Create_priv, Drop_priv, Grant_priv, References_priv, Index_priv, Alter_priv, Create_tmp_table_priv, Lock_tables_priv, Create_view_priv, Show_view_priv, Create_routine_priv, Alter_routine_priv, Execute_priv, Event_priv, Trigger_priv, Delete_history_priv) ON mysql.db TO 'canito_fence_owner'@'localhost';
GRANT SELECT (User, Host, Db, Table_name, Table_priv) ON mysql.tables_priv TO 'canito_fence_owner'@'localhost';
GRANT SELECT (User, Host, Db, Table_name, Column_name, Column_priv) ON mysql.columns_priv TO 'canito_fence_owner'@'localhost';
GRANT SELECT (User, Host, Db, Routine_name, Proc_priv) ON mysql.procs_priv TO 'canito_fence_owner'@'localhost';
GRANT SELECT (User, Host, Role, Admin_option) ON mysql.roles_mapping TO 'canito_fence_owner'@'localhost';
GRANT SELECT (User, Host, Proxied_user, Proxied_host, With_grant) ON mysql.proxies_priv TO 'canito_fence_owner'@'localhost';

CREATE ALGORITHM=UNDEFINED DEFINER='canito_fence_owner'@'localhost' SQL SECURITY DEFINER VIEW mysql.canito_fence_accounts AS
SELECT g.User AS username, g.Host AS host, u.is_role AS is_role,
u.max_user_connections AS connection_limit,
COALESCE(JSON_UNQUOTE(JSON_EXTRACT(g.Priv, '$.account_locked')), 'false') AS locked,
COALESCE(CAST(JSON_EXTRACT(g.Priv, '$.access') AS UNSIGNED), 0) AS global_access,
((COALESCE(CAST(JSON_EXTRACT(g.Priv, '$.access') AS UNSIGNED), 0) & 4295000064) <> 0) AS unlimited
FROM mysql.global_priv g JOIN mysql.user u ON BINARY u.User=BINARY g.User AND BINARY u.Host=BINARY g.Host;

CREATE ALGORITHM=UNDEFINED DEFINER='canito_fence_owner'@'localhost' SQL SECURITY DEFINER VIEW mysql.canito_fence_grants AS
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'SELECT' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Select_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'INSERT' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Insert_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'UPDATE' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Update_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'DELETE' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Delete_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'CREATE' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Create_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'DROP' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Drop_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'GRANT' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Grant_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'REFERENCES' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE References_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'INDEX' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Index_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'ALTER' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Alter_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'CREATE TMP TABLE' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Create_tmp_table_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'LOCK TABLES' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Lock_tables_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'CREATE VIEW' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Create_view_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'SHOW VIEW' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Show_view_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'CREATE ROUTINE' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Create_routine_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'ALTER ROUTINE' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Alter_routine_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'EXECUTE' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Execute_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'EVENT' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Event_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'TRIGGER' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Trigger_priv='Y'
UNION ALL
SELECT User AS username, Host AS host, 'SCHEMA' AS scope, Db AS schema_name, '' AS table_name, '' AS column_name, 'DELETE HISTORY' AS privilege, Grant_priv AS grantable FROM mysql.db WHERE Delete_history_priv='Y'
UNION ALL
SELECT User, Host, 'TABLE', Db, Table_name, '', CAST(Table_priv AS CHAR), IF(FIND_IN_SET('Grant',Table_priv),'Y','N') FROM mysql.tables_priv WHERE Table_priv<>''
UNION ALL
SELECT User, Host, 'COLUMN', Db, Table_name, Column_name, CAST(Column_priv AS CHAR), 'N' FROM mysql.columns_priv WHERE Column_priv<>''
UNION ALL
SELECT User, Host, 'ROUTINE', Db, Routine_name, '', CAST(Proc_priv AS CHAR), IF(FIND_IN_SET('Grant',Proc_priv),'Y','N') FROM mysql.procs_priv WHERE Proc_priv<>''
UNION ALL
SELECT User, Host, 'ROLE', '', Role, '', 'ROLE', Admin_option FROM mysql.roles_mapping
UNION ALL
SELECT User, Host, 'PROXY', Proxied_host, Proxied_user, '', 'PROXY', IF(With_grant,'Y','N') FROM mysql.proxies_priv;
