-- Hashes only; does not export clinical rows. Run with psql, not as application SQL.
BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL TIME ZONE 'America/La_Paz';
SET LOCAL DateStyle='ISO, YMD';
SELECT format(
 'SELECT %L AS table_name,count(*) AS rows,md5(COALESCE(string_agg(row_to_json(t)::text,E''\n'' ORDER BY row_to_json(t)::text),'''')) AS content_md5 FROM %I.%I t;',
 schemaname||'.'||tablename,schemaname,tablename)
FROM pg_tables WHERE schemaname IN ('public','cupos') ORDER BY schemaname,tablename
\gexec
COMMIT;
