// After a contract run: compares the rows each backend wrote for the users of its own run
// (emails containing its RUN marker), with ids, timestamps and markers normalised.
//   node tests/contract/dbcompare.mjs <nodeRun> <phpRun>
// DB credentials come from backend-php/.env (read here, never printed). Refuses every DB but the
// isolated PHP migration test database and validates the restricted account grants before queries.
import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const rootDir = path.resolve(here, '../../..')
const phpDir = path.join(rootDir, 'backend-php')
const serverDir = path.join(rootDir, 'server')
const require = createRequire(path.join(serverDir, 'package.json'))
const mysql = require('mysql2/promise')
const env = Object.fromEntries(
  fs.readFileSync(path.join(phpDir, '.env'), 'utf8').split(/\r?\n/).filter((l) => /^\w+=/.test(l)).map((l) => {
    const i = l.indexOf('=')
    return [l.slice(0, i), l.slice(i + 1).replace(/^["']|["']$/g, '')]
  }),
)
if (env.DB_NAME !== 'conference_cms_php_test' || env.DB_USER !== 'cms_php_test' || !['127.0.0.1', 'localhost'].includes(env.DB_HOST)) {
  throw new Error('Refusing DB comparison unless backend-php/.env targets conference_cms_php_test as cms_php_test.')
}
const [nodeRun, phpRun, module] = process.argv.slice(2)
if (!nodeRun || !phpRun || nodeRun === phpRun) throw new Error('Usage: node dbcompare.mjs <nodeRun> <phpRun>')
const db = await mysql.createConnection({ host: env.DB_HOST, port: Number(env.DB_PORT || 3306), user: env.DB_USER, password: env.DB_PASSWORD, database: env.DB_NAME, timezone: 'Z' })
const [[identity]] = await db.query('SELECT DATABASE() AS db')
const [grantRows] = await db.query('SHOW GRANTS FOR CURRENT_USER()')
const grants = grantRows.map((row) => Object.values(row)[0]).join('\n')
if (identity.db !== 'conference_cms_php_test' || (grants.match(/GRANT /g) ?? []).length !== 2 || !grants.includes('`conference_cms_php_test`.*')) {
  await db.end()
  throw new Error('Refusing DB comparison because the connected database identity or grant scope is unexpected.')
}

const QUERIES = module === 'me' ? {
  profile: `SELECT email, institution, country, orcid, photo_path FROM users WHERE email LIKE ? ORDER BY email`,
  audit: `SELECT a.action, a.entity_type, a.entity_id = u.id AS correct_entity, a.old_values, a.new_values
    FROM audit_logs a JOIN users u ON a.actor_user_id = u.id
    WHERE u.email LIKE ? AND a.action IN ('profile.update', 'profile.photo_path') ORDER BY a.occurred_at, a.action`,
  notifications: `SELECT n.title, n.read_at IS NOT NULL AS is_read
    FROM notifications n JOIN users u ON n.user_id = u.id WHERE u.email LIKE ? ORDER BY n.title`,
} : module === 'notificationDependencies' ? {
  approvals: `SELECT rr.status, rr.role_code, rr.reviewed_at IS NOT NULL AS reviewed, reviewer.email AS reviewer
    FROM role_requests rr JOIN users u ON u.id = rr.user_id JOIN users reviewer ON reviewer.id = rr.reviewed_by
    WHERE u.email LIKE ?`,
  memberships: `SELECT m.status, m.role_code, adder.email AS adder
    FROM conference_members m JOIN users u ON u.id = m.user_id JOIN users adder ON adder.id = m.added_by
    WHERE u.email LIKE ?`,
  approvalAudit: `SELECT a.action, a.entity_type, a.new_values, a.conference_id = rr.conference_id AS scoped
    FROM audit_logs a JOIN role_requests rr ON a.entity_id = rr.id JOIN users u ON u.id = rr.user_id
    WHERE u.email LIKE ? AND a.action = 'role_request.approve'`,
  approvalEmails: `SELECT e.recipient_email, e.subject, e.template_data, e.status, e.entity_type, e.conference_id = rr.conference_id AS scoped
    FROM email_logs e JOIN role_requests rr ON e.entity_id = rr.id JOIN users u ON u.id = rr.user_id
    WHERE u.email LIKE ? AND e.template_key = 'role_request_approved'`,
  approvalNotifications: `SELECT n.type, n.title, n.body, n.link_path, n.entity_type, n.conference_id = rr.conference_id AS scoped
    FROM notifications n JOIN role_requests rr ON n.entity_id = rr.id JOIN users u ON u.id = rr.user_id
    WHERE u.email LIKE ? AND n.title = 'Role request approved'`,
} : module === 'roleRejection' ? {
  rejection: `SELECT rr.status, rr.role_code, rr.reject_reason, rr.reviewed_at IS NOT NULL AS reviewed, reviewer.email AS reviewer,
    (SELECT COUNT(*) FROM conference_members m WHERE m.user_id = u.id AND m.conference_id = rr.conference_id) AS memberships
    FROM role_requests rr JOIN users u ON u.id = rr.user_id JOIN users reviewer ON reviewer.id = rr.reviewed_by
    WHERE u.email LIKE ?`,
  rejectAudit: `SELECT a.action, a.entity_type, a.new_values, a.conference_id = rr.conference_id AS scoped
    FROM audit_logs a JOIN role_requests rr ON a.entity_id = rr.id JOIN users u ON u.id = rr.user_id
    WHERE u.email LIKE ? AND a.action = 'role_request.reject'`,
  rejectEmails: `SELECT e.recipient_email, e.subject, e.template_data, e.status, e.entity_type, e.conference_id = rr.conference_id AS scoped
    FROM email_logs e JOIN role_requests rr ON e.entity_id = rr.id JOIN users u ON u.id = rr.user_id
    WHERE u.email LIKE ? AND e.template_key = 'role_request_rejected'`,
  rejectNotifications: `SELECT n.type, n.title, n.body, n.link_path, n.entity_type, n.conference_id = rr.conference_id AS scoped
    FROM notifications n JOIN role_requests rr ON n.entity_id = rr.id JOIN users u ON u.id = rr.user_id
    WHERE u.email LIKE ? AND n.title = 'Role request rejected'`,
} : module === 'supporters' ? {
  supporters: `SELECT s.name, s.tier, s.logo_path, s.website_url, s.display_order, s.is_active
    FROM conference_supporters s JOIN conferences c ON s.conference_id = c.id WHERE c.slug LIKE ? ORDER BY s.tier, s.display_order`,
  supporterAudit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, u.email AS actor
    FROM audit_logs a JOIN conferences c ON a.conference_id = c.id JOIN users u ON u.id = a.actor_user_id
    WHERE c.slug LIKE ? AND a.action LIKE 'supporter.%' ORDER BY a.occurred_at, a.action`,
} : module === 'speakers' ? {
  speakers: `SELECT s.full_name, s.designation, s.affiliation, s.bio, s.research_topics, s.photo_path, s.speaker_type, s.display_order, s.is_public
    FROM conference_speakers s JOIN conferences c ON s.conference_id = c.id WHERE c.slug LIKE ? ORDER BY s.display_order`,
  speakerAudit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, u.email AS actor
    FROM audit_logs a JOIN conferences c ON a.conference_id = c.id JOIN users u ON u.id = a.actor_user_id
    WHERE c.slug LIKE ? AND a.action LIKE 'speaker.%' ORDER BY a.occurred_at, a.action`,
} : module === 'committees' ? {
  committees: `SELECT t.name, t.committee_type, t.description, t.display_order, t.is_public
    FROM committees t JOIN conferences c ON t.conference_id = c.id WHERE c.slug LIKE ? ORDER BY t.display_order`,
  committeeMembers: `SELECT t.name, m.display_name, m.affiliation, m.country, m.member_role, m.display_order
    FROM committee_members m JOIN committees t ON m.committee_id = t.id JOIN conferences c ON t.conference_id = c.id
    WHERE c.slug LIKE ? ORDER BY t.display_order, m.display_order`,
  committeeAudit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, u.email AS actor
    FROM audit_logs a JOIN conferences c ON a.conference_id = c.id JOIN users u ON u.id = a.actor_user_id
    WHERE c.slug LIKE ? AND a.action LIKE 'committee.%' ORDER BY a.occurred_at, a.action`,
} : module === 'memberInvitations' ? {
  invitations: `SELECT i.email, i.role_code, i.status, LENGTH(i.token_hash) AS hash_length,
    i.responded_at IS NOT NULL AS responded, u.password_hash IS NOT NULL AS can_sign_in,
    (SELECT COUNT(*) FROM conference_members m WHERE m.conference_id = i.conference_id AND m.user_id = i.user_id) AS members,
    ABS(TIMESTAMPDIFF(SECOND, e.queued_at, i.expires_at) - 604800) <= 1 AS correct_expiry
    FROM conference_invitations i JOIN users u ON u.id = i.user_id JOIN email_logs e ON e.id = i.email_log_id
    JOIN conferences c ON c.id = i.conference_id WHERE c.slug LIKE ? ORDER BY i.email`,
  invitationDelivery: `SELECT e.recipient_email, e.subject, e.status, e.sent_at IS NOT NULL AS sent, e.attempts,
    JSON_REMOVE(e.template_data, '$.expires_at') AS template
    FROM email_logs e JOIN conferences c ON c.id = e.conference_id
    WHERE c.slug LIKE ? AND e.template_key = 'member_invitation' ORDER BY e.recipient_email, e.id`,
  invitationAudit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, u.email AS actor
    FROM audit_logs a JOIN conferences c ON c.id = a.conference_id JOIN users u ON u.id = a.actor_user_id
    WHERE c.slug LIKE ? AND a.entity_type = 'conference_invitations' ORDER BY a.occurred_at, a.action`,
} : module === 'members' ? {
  members: `SELECT u.email, m.role_code, m.status, m.max_review_load FROM conference_members m
    JOIN users u ON u.id = m.user_id JOIN conferences c ON c.id = m.conference_id WHERE c.slug LIKE ?
    ORDER BY u.email, m.role_code`,
  reviewerTracks: `SELECT u.email, t.name FROM reviewer_tracks rt JOIN users u ON u.id = rt.user_id
    JOIN conference_tracks t ON t.id = rt.track_id AND t.conference_id = rt.conference_id
    JOIN conferences c ON c.id = rt.conference_id WHERE c.slug LIKE ? ORDER BY u.email, t.name`,
  memberAudit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, u.email AS actor
    FROM audit_logs a JOIN conferences c ON a.conference_id = c.id JOIN users u ON u.id = a.actor_user_id
    WHERE c.slug LIKE ? AND a.action LIKE 'member.%' ORDER BY a.occurred_at, a.action`,
} : module === 'conferenceSettings' ? {
  conferenceSettings: `SELECT s.review_mode, s.reviews_required, s.allowed_file_types, s.bidding_start_at,
    s.bidding_end_at, s.default_currency, s.review_reminder_days_before
    FROM conference_settings s JOIN conferences c ON c.id = s.conference_id WHERE c.slug LIKE ?`,
  conferenceSettingsAudit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, u.email AS actor, a.entity_id = c.id AS scoped
    FROM audit_logs a JOIN conferences c ON a.conference_id = c.id JOIN users u ON u.id = a.actor_user_id
    WHERE c.slug LIKE ? AND a.action = 'settings.update' ORDER BY a.occurred_at, a.id`,
} : module === 'deadlines' ? {
  deadlines: `SELECT d.deadline_type, d.opens_at, d.closes_at, d.is_public
    FROM conference_deadlines d JOIN conferences c ON c.id = d.conference_id WHERE c.slug LIKE ? ORDER BY d.deadline_type`,
  deadlineAudit: `SELECT a.action, a.entity_type, a.entity_id, a.old_values, a.new_values, u.email AS actor
    FROM audit_logs a JOIN conferences c ON a.conference_id = c.id JOIN users u ON u.id = a.actor_user_id
    WHERE c.slug LIKE ? AND a.action = 'conference.deadline.update' ORDER BY a.occurred_at, a.entity_id`,
} : module === 'tracks' ? {
  tracks: `SELECT t.code, t.name, t.description, t.display_order, t.is_active
    FROM conference_tracks t JOIN conferences c ON c.id = t.conference_id WHERE c.slug LIKE ? ORDER BY t.display_order`,
  trackAudit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, u.email AS actor, t.display_order
    FROM audit_logs a JOIN conferences c ON a.conference_id = c.id JOIN users u ON u.id = a.actor_user_id
    LEFT JOIN conference_tracks t ON a.entity_id = t.id AND t.conference_id = c.id
    WHERE c.slug LIKE ? AND a.entity_type = 'conference_tracks' ORDER BY a.occurred_at, a.action`,
} : module === 'conferenceManage' ? {
  conference: `SELECT name, tagline, theme, welcome_text, contact_email, logo_path, banner_path, primary_color
    FROM conferences WHERE slug LIKE ? AND status <> 'draft'`,
  conferenceAudit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, u.email AS actor, a.entity_id = c.id AS scoped
    FROM audit_logs a JOIN conferences c ON a.conference_id = c.id JOIN users u ON u.id = a.actor_user_id
    WHERE c.slug LIKE ? AND a.action IN ('conference.update', 'conference.logo_path', 'conference.banner_path')
    ORDER BY a.occurred_at, a.action`,
} : module === 'platformSettings' ? {
  settingsAudit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, a.user_agent,
    s.setting_value, a.actor_user_id = s.updated_by AS correct_updater
    FROM audit_logs a JOIN platform_settings s ON s.setting_key = a.entity_id
    WHERE a.action = 'platform_settings.update' AND a.user_agent LIKE ? ORDER BY a.occurred_at`,
} : {
  users: `SELECT email, full_name, phone, status, failed_login_count, locked_until IS NOT NULL AS locked, password_hash LIKE '$2%' AS bcrypt FROM users WHERE email LIKE ? ORDER BY email`,
  audit: `SELECT a.action, a.entity_type, a.old_values, a.new_values, a.user_agent FROM audit_logs a JOIN users u ON u.id = a.actor_user_id WHERE u.email LIKE ? ORDER BY a.occurred_at, a.action`,
  emails: `SELECT e.recipient_email, e.template_key, e.subject, e.template_data, e.status FROM email_logs e WHERE e.recipient_email LIKE ? ORDER BY e.queued_at, e.template_key`,
  role_requests: `SELECT r.role_code, r.status FROM role_requests r JOIN users u ON u.id = r.user_id WHERE u.email LIKE ? ORDER BY r.role_code`,
  members: `SELECT m.role_code, m.status FROM conference_members m JOIN users u ON u.id = m.user_id WHERE u.email LIKE ? ORDER BY m.role_code`,
  registrations: `SELECT r.status, r.amount_due, r.currency, LENGTH(r.qr_token) AS qr_len FROM registrations r JOIN users u ON u.id = r.user_id WHERE u.email LIKE ?`,
  sessions: `SELECT s.remember_me, s.is_admin_session, s.revoked_at IS NOT NULL AS revoked, TIMESTAMPDIFF(SECOND, s.created_at, s.expires_at) AS ttl_seconds, LENGTH(s.token_hash) AS hash_len FROM auth_sessions s JOIN users u ON u.id = s.user_id WHERE u.email LIKE ? ORDER BY s.created_at`,
}

const norm = (v, run) =>
  JSON.stringify(v, (k, x) => (x instanceof Date ? '<ts>' : x))
    .replaceAll(run, '<RUN>')
    .replaceAll(run.toUpperCase(), '<RUN>')
    .replace(/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/gi, '<uuid>')
    .replace(/token=[A-Za-z0-9_-]{20,}/g, 'token=<token>')
    .replace(/-R\d{4}/g, '-R<n>')

let bad = 0
for (const [name, sql] of Object.entries(QUERIES)) {
  const [a] = await db.query(sql, [`%${nodeRun}%`])
  const [b] = await db.query(sql, [`%${phpRun}%`])
  if (name === 'sessions' && a.length === b.length) {
    const sessionPolicyMatches = [a, b].every((rows) => rows.every((row) => {
      const expectedSeconds = Number(row.is_admin_session) ? 1800 : Number(row.remember_me) ? 2592000 : 43200
      return [expectedSeconds, expectedSeconds - 1].includes(Number(row.ttl_seconds))
    }))
    const sameSessionEffects = JSON.stringify(a.map(({ ttl_seconds, ...row }) => row))
      === JSON.stringify(b.map(({ ttl_seconds, ...row }) => row))
    if (sessionPolicyMatches && sameSessionEffects) {
      console.log(`ok   ${name} (${a.length} rows; both backends meet exact TTL policy with at most 1s insert-time quantization)`)
      continue
    }
  }
  const [x, y] = [norm(a, nodeRun), norm(b, phpRun)]
  const missingEffects = (module === 'me' && a.length === 0)
    || (['notificationDependencies', 'roleRejection'].includes(module)
      && (a.length !== 1 || ('scoped' in a[0] && Number(a[0].scoped) !== 1)))
    || (name === 'rejection' && (a[0]?.status !== 'rejected' || Number(a[0]?.memberships) !== 0))
    || (module === 'conferenceManage' && a.length !== (name === 'conference' ? 1 : 7))
    || (module === 'tracks' && a.length !== (name === 'tracks' ? 2 : 5))
    || (module === 'deadlines' && a.length !== (name === 'deadlines' ? 2 : 3))
    || (module === 'conferenceSettings' && a.length !== (name === 'conferenceSettings' ? 1 : 3))
    || (module === 'members' && a.length !== { members: 2, reviewerTracks: 1, memberAudit: 4 }[name])
    || (module === 'memberInvitations' && a.length !== { invitations: 2, invitationDelivery: 3, invitationAudit: 4 }[name])
    || (module === 'memberInvitations' && name === 'invitations'
      && a.some((row) => row.hash_length !== 64 || Number(row.members) !== 0 || Number(row.correct_expiry) !== 1))
    || (module === 'memberInvitations' && name === 'invitationDelivery'
      && a.some((row) => row.status !== 'sent' || row.template?.accept_url !== '[redacted]'))
    || (module === 'committees' && a.length !== { committees: 1, committeeMembers: 1, committeeAudit: 11 }[name])
    || (module === 'speakers' && a.length !== { speakers: 1, speakerAudit: 9 }[name])
    || (module === 'supporters' && a.length !== { supporters: 2, supporterAudit: 10 }[name])
    || (name === 'settingsAudit' && (a.length !== 1 || Number(a[0].correct_updater) !== 1
      || JSON.stringify(a[0].new_values) !== JSON.stringify(a[0].setting_value)))
  if (x !== y || missingEffects) {
    bad++
    console.log(`DIFF ${name}\n  node: ${x}\n  php : ${y}`)
  } else console.log(`ok   ${name} (${a.length} rows)`)
}
await db.end()
process.exit(bad ? 1 : 0)
