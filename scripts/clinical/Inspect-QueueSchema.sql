-- Read-only catalog evidence. No clinical rows, credentials or tokens are exported.
BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
SELECT jsonb_pretty(jsonb_build_object(
 'database',current_database(),'server_version',current_setting('server_version'),'timezone',current_setting('TimeZone'),
 'domain_table_count',(SELECT count(*) FROM pg_tables WHERE schemaname IN ('public','cupos')),
 'tables',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.schemaname,t.tablename) FROM (
   SELECT schemaname,tablename,tableowner FROM pg_tables WHERE schemaname IN ('public','cupos')) t),
 'views',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.schemaname,t.viewname) FROM (
   SELECT schemaname,viewname,md5(definition) AS definition_md5 FROM pg_views WHERE schemaname IN ('public','cupos')) t),
 'functions',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.signature) FROM (
   SELECT p.oid::regprocedure::text AS signature,pg_get_userbyid(p.proowner) AS owner,p.prosecdef AS security_definer,
     p.proconfig AS settings,p.prorettype::regtype::text AS return_type,md5(replace(p.prosrc,chr(13),'')) AS body_md5,
     has_function_privilege('clinica_app',p.oid,'EXECUTE') AS runtime_execute,
     EXISTS(SELECT 1 FROM aclexplode(COALESCE(p.proacl,acldefault('f',p.proowner))) a WHERE a.grantee=0 AND a.privilege_type='EXECUTE') AS public_execute
   FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname IN ('public','cupos') AND p.prokind='f') t),
 'constraints',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.table_name,t.name) FROM (
   SELECT c.conrelid::regclass::text AS table_name,c.conname AS name,c.contype AS type,c.convalidated AS validated,
     pg_get_constraintdef(c.oid) AS definition,c.confrelid::regclass::text AS referenced_table
   FROM pg_constraint c JOIN pg_namespace n ON n.oid=c.connamespace WHERE n.nspname IN ('public','cupos')) t),
 'indexes',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.table_name,t.name) FROM (
   SELECT i.indrelid::regclass::text AS table_name,i.indexrelid::regclass::text AS name,i.indisvalid AS valid,
     i.indisready AS ready,i.indisunique AS unique_index,pg_get_indexdef(i.indexrelid) AS definition
   FROM pg_index i JOIN pg_class c ON c.oid=i.indrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname IN ('public','cupos')) t),
 'triggers',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.table_name,t.name) FROM (
   SELECT g.tgrelid::regclass::text AS table_name,g.tgname AS name,g.tgenabled AS enabled,pg_get_triggerdef(g.oid) AS definition
   FROM pg_trigger g JOIN pg_class c ON c.oid=g.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace
   WHERE n.nspname IN ('public','cupos') AND NOT g.tgisinternal) t),
 'columns',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.table_name,t.position) FROM (
   SELECT a.attrelid::regclass::text AS table_name,a.attnum AS position,a.attname AS name,format_type(a.atttypid,a.atttypmod) AS type,a.attnotnull AS not_null
   FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid JOIN pg_namespace n ON n.oid=c.relnamespace
   WHERE n.nspname IN ('public','cupos') AND c.relkind='r' AND a.attnum>0 AND NOT a.attisdropped) t),
 'runtime_table_privileges',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.table_name) FROM (
   SELECT c.oid::regclass::text AS table_name,has_table_privilege('clinica_app',c.oid,'SELECT') AS select_allowed,
     has_table_privilege('clinica_app',c.oid,'INSERT') AS insert_allowed,has_table_privilege('clinica_app',c.oid,'UPDATE') AS update_allowed,
     has_table_privilege('clinica_app',c.oid,'DELETE') AS delete_allowed
   FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname IN ('public','cupos') AND c.relkind='r') t),
 'roles',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.rolname) FROM (
   SELECT rolname,rolsuper,rolcreatedb,rolcreaterole,rolcanlogin,rolinherit FROM pg_roles WHERE rolname LIKE 'clinica\_%' ESCAPE '\') t),
 'versions',(SELECT jsonb_agg(to_jsonb(t) ORDER BY t.installed_rank) FROM (
   SELECT installed_rank,version,description,script,checksum,success FROM public.flyway_schema_history) t),
 'priority_manifest',obj_description(to_regnamespace('cupos'),'pg_namespace'),
 'v19_marker',obj_description(to_regclass('public.uq_citas_medico_atencion_abierta'),'pg_class'),
 'open_conflict_resources',(SELECT count(*) FROM (SELECT cod_med FROM public.citas
   WHERE estado='En Espera' AND hora_inicio_atencion IS NOT NULL AND fecha_atencion IS NULL GROUP BY cod_med HAVING count(*)>1) t)
));
COMMIT;
