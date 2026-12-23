#!/usr/bin/env bash
# Times the application's heaviest and fastest-growing statements inside a MySQL container holding a SYNTHETIC copy.
# Each statement runs 20 times in one session (single client): the figure is query latency, not connection overhead.
#   bash scripts/test-lab/scale-bench.sh <container> <root-password> <label> [query-key-pattern]
# Used for DATABASE_BENCHMARK_REPORT.md (Scenario B vs C). Never point it at the operational database.
set -euo pipefail
export MSYS_NO_PATHCONV=1
export PATH="$PATH:/c/Program Files/Docker/Docker/resources/bin"
C=$1; PW=$2; LABEL=$3; ONLY=${4:-}; REPS=20
case "$C" in cms-live*) echo "Refusing: operational container"; exit 2;; esac
db() { docker exec -i -e MYSQL_PWD="$PW" "$C" mysql -uroot -N conference_cms_scale "$@"; }
read -r CONF AUTHOR USER < <(echo "SELECT c.id,
  (SELECT created_by FROM submissions WHERE conference_id=c.id ORDER BY submission_code LIMIT 1),
  (SELECT id FROM users WHERE email='load-1@example.com')
  FROM conferences c WHERE c.slug='e2e-conf'" | db)
HEAD="SET @c='$CONF', @a='$AUTHOR', @u='$USER', @now=NOW(3);
SET @rn=(SELECT LOWER(registration_number) FROM registrations WHERE conference_id=@c ORDER BY registered_at DESC LIMIT 1);"
declare -A Q
Q[01_submissions_overview]="SELECT s.id, s.submission_code, s.title, s.status, t.name AS track_name, s.submitted_at, COALESCE(agg.assignment_count, 0), COALESCE(agg.completed_count, 0), agg.avg_score FROM submissions s JOIN conference_tracks t ON t.id = s.track_id LEFT JOIN (SELECT ra.submission_id, CAST(SUM(ra.status <> 'cancelled') AS SIGNED) AS assignment_count, CAST(SUM(r.status = 'submitted') AS SIGNED) AS completed_count, AVG(CASE WHEN r.status = 'submitted' THEN r.overall_score END) AS avg_score FROM review_assignments ra LEFT JOIN reviews r ON r.assignment_id = ra.id WHERE ra.conference_id = @c GROUP BY ra.submission_id) agg ON agg.submission_id = s.id WHERE s.conference_id = @c AND s.deleted_at IS NULL ORDER BY s.updated_at DESC"
Q[02_registrations_page]="SELECT r.id, r.registration_number, u.full_name, u.email, g.name, r.status, r.amount_due, (SELECT COALESCE(SUM(p.amount - p.refunded_amount), 0) FROM payments p WHERE p.registration_id = r.id AND p.status = 'successful'), r.registered_at, EXISTS (SELECT 1 FROM conference_members am WHERE am.conference_id = r.conference_id AND am.user_id = r.user_id AND am.role_code = 'attendee' AND am.status = 'active') FROM (SELECT r.id FROM registrations r WHERE r.conference_id = @c ORDER BY r.registered_at DESC LIMIT 50 OFFSET 0) page JOIN registrations r ON r.id = page.id JOIN users u ON u.id = r.user_id JOIN registration_categories g ON g.id = r.category_id ORDER BY r.registered_at DESC"
Q[03_registrations_count]="SELECT COUNT(*) FROM registrations r WHERE r.conference_id = @c"
Q[04_admin_users_page]="SELECT id,full_name,email,phone,status,failed_login_count,locked_until,created_at FROM users ORDER BY created_at DESC LIMIT 50 OFFSET 0"
Q[05_admin_users_count]="SELECT COUNT(*) FROM users"
Q[06_public_conference_list]="SELECT id, slug, code, name, short_name, tagline, theme, description, start_date, end_date, city, country, logo_path, banner_path, primary_color, venue_name, address, location_map_url, contact_email, contact_phone, website_url, status FROM conferences WHERE status <> 'draft' AND deleted_at IS NULL ORDER BY start_date ASC"
Q[07_audit_recent]="SELECT a.id, a.occurred_at, u.full_name, a.action, a.entity_type, a.entity_id FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id ORDER BY a.id DESC LIMIT 50"
Q[08_audit_by_conference]="SELECT a.id, a.occurred_at, u.full_name, a.action, a.entity_type, a.entity_id FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id WHERE a.conference_id = @c ORDER BY a.occurred_at DESC LIMIT 50"
Q[09_audit_last_7_days]="SELECT a.id, a.occurred_at, u.full_name, a.action, a.entity_type, a.entity_id FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id WHERE a.occurred_at >= @now - INTERVAL 7 DAY ORDER BY a.occurred_at DESC LIMIT 50"
Q[10_email_log_page]="SELECT id, conference_id, recipient_email, template_key, subject, status, attempts, queued_at, sent_at FROM email_logs ORDER BY queued_at DESC, id DESC LIMIT 50 OFFSET 0"
Q[11_email_log_count]="SELECT COUNT(*) FROM email_logs"
Q[12_users_last_30_days]="SELECT created_at FROM users WHERE created_at BETWEEN @now - INTERVAL 30 DAY AND @now"
Q[13_author_submissions]="SELECT s.id, s.submission_code, s.title, s.status FROM (SELECT id FROM submissions WHERE created_by = @a UNION SELECT submission_id FROM submission_authors WHERE user_id = @a) own JOIN submissions s ON s.id = own.id AND s.deleted_at IS NULL ORDER BY s.updated_at DESC"
Q[15_audit_by_action]="SELECT a.id, a.occurred_at, u.full_name, a.action, a.entity_type, a.entity_id FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id WHERE a.action = 'review.submit' ORDER BY a.occurred_at DESC LIMIT 50"
Q[14_my_notifications]="SELECT id, conference_id, type, title, body, link_path, read_at, created_at FROM notifications WHERE user_id = @u ORDER BY created_at DESC LIMIT 50"
# Added 2026-12-20 (FINAL_DATABASE_ENGINEERING_REPORT.md): desk ticket-code lookup before (16) and after (17) DBE-2, the
# e-mail worker's claim (18, without FOR UPDATE; with the application's FORCE INDEX since 2026-12-23, DBE-5) and the
# rows the daily session clean-up reads (19, as a SELECT).
Q[16_ticket_code_upper_before]="SELECT r.id, r.status, u.full_name, c.name FROM registrations r JOIN users u ON u.id = r.user_id JOIN registration_categories c ON c.id = r.category_id WHERE r.conference_id = @c AND UPPER(r.registration_number) = UPPER(@rn) LIMIT 1"
Q[17_ticket_code_after]="SELECT r.id, r.status, u.full_name, c.name FROM registrations r JOIN users u ON u.id = r.user_id JOIN registration_categories c ON c.id = r.category_id WHERE r.registration_number = UPPER(@rn) AND r.conference_id = @c LIMIT 1"
Q[18_email_worker_claim]="SELECT id FROM email_logs FORCE INDEX (email_logs_queue_idx) WHERE (status = 'queued' OR (status = 'failed' AND attempts < 5 AND updated_at < DATE_SUB(NOW(3), INTERVAL POW(2, attempts) MINUTE))) ORDER BY queued_at LIMIT 20"
Q[19_session_cleanup_rows]="SELECT COUNT(*) FROM auth_sessions WHERE (expires_at < NOW(3) OR revoked_at IS NOT NULL)"
# Fixed cost of one batch (docker exec + client start-up), measured with SELECT 1 and subtracted from every figure.
ov=0; for i in 1 2 3; do s=$(date +%s%N); { echo "$HEAD"; for j in $(seq $REPS); do echo "SELECT 1;"; done; } | db >/dev/null; e=$(date +%s%N); ov=$(( ov + e - s )); done; ov=$(( ov / 3 ))
echo "label,query,ms_per_call,rows"
for k in $(printf '%s\n' "${!Q[@]}" | sort | grep -E -- "${ONLY:-.}"); do
  rows=$( { echo "$HEAD"; echo "${Q[$k]};"; } | db | wc -l)
  { echo "$HEAD"; echo "${Q[$k]};"; } | db >/dev/null   # warm the buffer pool once, as in steady use
  body=$(for i in $(seq $REPS); do echo "${Q[$k]};"; done)
  s=$(date +%s%N); { echo "$HEAD"; echo "$body"; } | db >/dev/null; e=$(date +%s%N)
  echo "$LABEL,$k,$(awk "BEGIN{v=($e-$s-$ov)/1e6/$REPS; if (v<0) v=0; printf \"%.2f\", v}"),$rows"
done
