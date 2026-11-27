# PHP Migration Reference Data Export Guide

Use these read-only queries manually in MySQL Workbench against the owner-selected source database. They contain no `USE`, DDL, or write statements. Do not run exports against a production system unless you have independently confirmed that is the intended local source. Never export `users`, authentication tables, session/token tables, or full conference membership/registration rows.

## Reference tables and columns

| Purpose | Table and relevant columns |
|---|---|
| Roles | `roles`: `code`, `name`, `scope`, `description`, `created_at` |
| Permission catalog | `permissions`: `code`, `module`, `description`, `created_at` |
| Role grants | `role_permissions`: `role_code`, `permission_code`, `created_at` |
| Deadline catalog | `deadline_types`: `code`, `name`, `is_window`, `sort_order`, `created_at` |
| Platform email templates | `email_templates`: `conference_id`, `template_key`, `subject`, `body_html`, `is_active`, `created_at`, `updated_at`. Export global defaults only (`conference_id IS NULL`) and inspect body text for accidental personal data before sharing. |
| Audience feature settings | `conference_settings`: `qa_minutes_after_end`, `audience_feedback_closes_at`, `schedule_change_emails`, `audience_abstracts_enabled`, `public_abstracts_enabled`; each row is conference-specific and keyed by `conference_id`. |
| Audience role membership (diagnostic only) | `conference_members`: relevant columns are `conference_id`, `user_id`, `role_code`, `status`. Do not export rows because they identify people. The aggregate query below is sufficient for a non-identifying count. |

The six audience permission codes referenced by current Node handlers are `audience.ask_question`, `audience.download_materials`, `audience.give_feedback`, `audience.moderate`, `audience.view_accepted_abstracts`, and `audience.view_content`. They and their seven role grants were present in the validated export and are imported. The expected historical `database/09_audience.sql` membership backfill is not available in this checkout. Queries recover existing values; they do not define or infer backfill behavior.

## Read-only queries

Run each query separately in Workbench. Export the result grid only.

```sql
SELECT code, name, scope, description, created_at
FROM roles
ORDER BY code;
```

```sql
SELECT code, module, description, created_at
FROM permissions
ORDER BY code;
```

```sql
SELECT role_code, permission_code, created_at
FROM role_permissions
ORDER BY role_code, permission_code;
```

```sql
SELECT code, name, is_window, sort_order, created_at
FROM deadline_types
ORDER BY sort_order, code;
```

```sql
SELECT template_key, subject, body_html, is_active
FROM email_templates
WHERE conference_id IS NULL
ORDER BY template_key;
```

```sql
SELECT conference_id,
       qa_minutes_after_end,
       audience_feedback_closes_at,
       schedule_change_emails,
       audience_abstracts_enabled,
       public_abstracts_enabled
FROM conference_settings
ORDER BY conference_id;
```

```sql
SELECT role_code, status, COUNT(*) AS membership_count
FROM conference_members
GROUP BY role_code, status
ORDER BY role_code, status;
```

The last query is an aggregate only. Do not export `conference_members.user_id`, `added_by`, or other row-level membership data. Audience feedback, questions, ratings, registrations, and submission consent are operational records, not reference data; do not export them.

## MySQL Workbench steps

1. Select and verify the intended source connection/schema yourself before running any query. The agent does not connect to the source database.
2. Execute each `SELECT` above individually. Confirm each result grid contains only the listed columns.
3. For role, permission, mapping, and deadline results, use the result-grid **Export recordset to an external file** action and save as CSV. Those result sets contain catalog values and no user records.
4. For email templates, first inspect the global rows in Workbench. Export only the platform templates needed for the migration; remove any row whose subject/body contains a real person, address, token, or other sensitive text. Template placeholders such as `{{full_name}}` are expected and are not personal data. Enable quoting for string fields and RFC 4180 escaping (embedded `"` must be doubled as `""`); do not use an export mode that leaves HTML quotes unescaped.
5. Treat conference-specific audience settings as a reference-only review. They contain source conference IDs and are not required to seed the isolated test database. Do not import source conference rows or IDs into PHP tests.
6. Do not use Workbench's full-schema Data Export wizard, table selection for all tables, or any command that creates a dump of users, registrations, memberships, submissions, sessions, or tokens.
7. Review the exported files before sharing them. They should contain only the query results, with no connection metadata, passwords, personal information, session tokens, or unrelated table data.

## Importer validation and current export status

The four catalog files (`roles.csv`, `permissions.csv`, `role_permissions.csv`, `deadline_types.csv`) passed strict UTF-8/RFC CSV parsing, required-column/value checks, duplicate-key checks, and mapping foreign-key checks. The replacement `email_templates_hex.csv` uses `template_key,subject_hex,body_html_hex,is_active`; the importer validates even-length hex, decodes UTF-8, rejects blank fields and sensitive-looking contents, and prefers this file over the earlier malformed plaintext CSV. The replacement contained 30 distinct global template records and was imported and verified against stored row hashes in `conference_cms_php_test`.

The four validated catalog files were imported idempotently into `conference_cms_php_test` using `cms_php_test`. The importer has a strict parser and checks the target DB, trust setting, grants, and row relationships before writing. Its modes are:

```powershell
cd backend-php
php scripts/import-reference-data.php --catalog-only
```

The full import can be repeated safely after validating any new export:

```powershell
cd backend-php
php scripts/import-reference-data.php
```

The full command parses all five files before opening the database connection. It uses transactional upserts only; it contains no delete, truncate, DDL, or schema migration operation.

The validated role, permission, mapping, deadline and global email-template records are loaded in `conference_cms_php_test`. The audience membership backfill still requires its canonical source definition; do not infer it from the aggregate membership count. That legacy backfill is separate from Phase 2 auth/invitation paths, which create memberships during signup/acceptance.
