\set ON_ERROR_STOP on
BEGIN;
CREATE SCHEMA IF NOT EXISTS schoolhub;

CREATE TABLE IF NOT EXISTS schoolhub.collections (
    collection text PRIMARY KEY,
    payload jsonb NOT NULL
) PARTITION BY LIST (collection);

CREATE TABLE IF NOT EXISTS schoolhub.identity_data PARTITION OF schoolhub.collections
    FOR VALUES IN ('users');
CREATE TABLE IF NOT EXISTS schoolhub.catalog_data PARTITION OF schoolhub.collections
    FOR VALUES IN ('groups', 'subjects', 'schedules', 'workshops', 'calendar', 'settings', 'teacherPreferences', 'teacherSubjects');
CREATE TABLE IF NOT EXISTS schoolhub.records_data PARTITION OF schoolhub.collections
    FOR VALUES IN ('grades', 'absences', 'attendance', 'enrollments', 'justificationRequests', 'incidencias');
CREATE TABLE IF NOT EXISTS schoolhub.operations_data PARTITION OF schoolhub.collections
    FOR VALUES IN ('notifications', 'systemLogs');

CREATE TABLE IF NOT EXISTS schoolhub.sessions (
    user_id text PRIMARY KEY,
    digest text NOT NULL UNIQUE,
    expires_at timestamptz NOT NULL
);

DO $roles$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'schoolhub_identidad') THEN
        CREATE ROLE schoolhub_identidad LOGIN;
        CREATE ROLE schoolhub_catalogo LOGIN;
        CREATE ROLE schoolhub_expedientes LOGIN;
        CREATE ROLE schoolhub_operaciones LOGIN;
        CREATE ROLE schoolhub_cloudrun LOGIN;
    END IF;
END
$roles$;

ALTER ROLE schoolhub_identidad PASSWORD :'identidad';
ALTER ROLE schoolhub_catalogo PASSWORD :'catalogo';
ALTER ROLE schoolhub_expedientes PASSWORD :'expedientes';
ALTER ROLE schoolhub_operaciones PASSWORD :'operaciones';
\if :{?cloudrun}
ALTER ROLE schoolhub_cloudrun PASSWORD :'cloudrun';
\endif

REVOKE ALL ON SCHEMA schoolhub FROM PUBLIC;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA schoolhub TO schoolhub_identidad, schoolhub_catalogo,
    schoolhub_expedientes, schoolhub_operaciones, schoolhub_cloudrun;
GRANT SELECT, UPDATE (payload) ON schoolhub.collections TO schoolhub_identidad, schoolhub_catalogo,
    schoolhub_expedientes, schoolhub_operaciones, schoolhub_cloudrun;

ALTER TABLE schoolhub.collections ENABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS leer ON schoolhub.collections;
CREATE POLICY leer ON schoolhub.collections FOR SELECT USING (true);
DROP POLICY IF EXISTS escribir ON schoolhub.collections;
CREATE POLICY escribir ON schoolhub.collections FOR UPDATE USING (
    CASE current_user
        WHEN 'schoolhub_cloudrun' THEN true
        WHEN 'schoolhub_identidad' THEN collection = 'users'
        WHEN 'schoolhub_catalogo' THEN collection IN ('groups', 'subjects', 'schedules', 'workshops',
            'calendar', 'settings', 'teacherPreferences', 'teacherSubjects', 'users')
        WHEN 'schoolhub_expedientes' THEN collection IN ('grades', 'absences', 'attendance',
            'enrollments', 'justificationRequests', 'incidencias')
        WHEN 'schoolhub_operaciones' THEN collection IN ('notifications', 'systemLogs')
        ELSE false
    END
);

GRANT SELECT ON schoolhub.sessions TO schoolhub_catalogo, schoolhub_expedientes, schoolhub_operaciones, schoolhub_cloudrun;
GRANT SELECT, INSERT, UPDATE, DELETE ON schoolhub.sessions TO schoolhub_identidad, schoolhub_cloudrun;

INSERT INTO schoolhub.collections (collection, payload)
SELECT collection, '[]'::jsonb FROM unnest(ARRAY[
    'users','groups','subjects','schedules','workshops','calendar','settings',
    'teacherPreferences','teacherSubjects','grades','absences','attendance',
    'enrollments','justificationRequests','incidencias','notifications','systemLogs'
]) AS collection
ON CONFLICT DO NOTHING;
COMMIT;

