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

const QUERIES = module === 'registrationBadgeFlow' ? {
  categories: `SELECT rc.code,rc.name,rc.description,rc.is_active,rc.display_order
    FROM registration_categories rc JOIN conferences c ON c.id=rc.conference_id WHERE c.slug LIKE ? ORDER BY rc.display_order,rc.name`,
  registration: `SELECT r.status,r.amount_due,r.currency,r.fee_id IS NULL AS no_fee,
      SUBSTRING_INDEX(r.registration_number,'-R',-1) AS sequence,
      LEFT(r.registration_number,LENGTH(c.code)+2)=CONCAT(c.code,'-R') AS code_matches,
      r.category_id IN (SELECT id FROM registration_categories WHERE conference_id=c.id AND code='general') AS default_category
    FROM registrations r JOIN conferences c ON c.id=r.conference_id WHERE c.slug LIKE ? ORDER BY r.registered_at`,
  counter: `SELECT current_value FROM conference_counters cc JOIN conferences c ON c.id=cc.conference_id
    WHERE c.slug LIKE ? AND cc.counter_key='registration'`,
  membership: `SELECT cm.role_code,cm.status FROM conference_members cm JOIN conferences c ON c.id=cm.conference_id
    WHERE c.slug LIKE ? AND cm.role_code IN ('author','attendee') ORDER BY cm.role_code`,
  email: `SELECT e.template_key,e.status,e.entity_type,e.conference_id=c.id AS scoped,
      e.entity_id=r.id AS linked,JSON_REMOVE(e.template_data,'$.registration_number','$.conference_code') AS template
    FROM email_logs e JOIN conferences c ON c.id=e.conference_id JOIN registrations r ON r.id=e.entity_id
    WHERE c.slug LIKE ? AND e.template_key='audience_ticket'`,
  audit: `SELECT a.action,a.entity_type,a.conference_id=c.id AS scoped,a.actor_user_id=r.user_id AS correct_actor
    FROM audit_logs a JOIN conferences c ON c.id=a.conference_id JOIN registrations r ON r.conference_id=c.id
    WHERE c.slug LIKE ? AND a.action IN ('registration.create','member.audience_granted') ORDER BY a.action`,
} : module === 'feedback' ? {
  survey: `SELECT s.title, s.intro, s.is_open, s.allow_anonymous, s.opens_at, s.closes_at,
      s.created_by = u.id AS correct_creator, c.slug
    FROM feedback_surveys s JOIN conferences c ON c.id = s.conference_id JOIN users u ON u.id = s.created_by
    WHERE c.slug LIKE ?`,
  questions: `SELECT q.position, q.builtin_key, q.kind, q.prompt, q.options, q.is_required
    FROM feedback_questions q JOIN feedback_surveys s ON s.id = q.survey_id JOIN conferences c ON c.id = s.conference_id
    WHERE c.slug LIKE ? ORDER BY q.position, q.created_at`,
  response: `SELECT r.is_anonymous, r.user_id IS NOT NULL AS has_private_actor, r.conference_id = c.id AS scoped,
      COUNT(a.id) AS answer_count
    FROM feedback_responses r JOIN conferences c ON c.id = r.conference_id LEFT JOIN feedback_answers a ON a.response_id = r.id
    WHERE c.slug LIKE ? GROUP BY r.id`,
  invitations: `SELECT COUNT(*) AS invitations FROM feedback_invitations i JOIN feedback_surveys s ON s.id = i.survey_id
    JOIN conferences c ON c.id = s.conference_id WHERE c.slug LIKE ?`,
  email: `SELECT e.template_key, e.status, e.entity_type, e.conference_id = c.id AS scoped,
      JSON_REMOVE(e.template_data, '$.link', '$.conference_code') AS template,
      LOCATE(c.code, e.subject) > 0 AS subject_has_conference_code
    FROM email_logs e JOIN conferences c ON c.id = e.conference_id WHERE c.slug LIKE ? AND e.template_key = 'feedback_invitation'`,
  audit: `SELECT a.action, a.entity_type, a.conference_id = c.id AS scoped, a.actor_user_id = m.user_id AS convenor_actor
    FROM audit_logs a JOIN conferences c ON c.id = a.conference_id
    JOIN conference_members m ON m.conference_id = c.id AND m.role_code = 'convenor' AND m.status = 'active'
    WHERE c.slug LIKE ? AND a.action IN ('feedback.survey_create','feedback.survey_open','feedback.invite') ORDER BY a.occurred_at,a.action`,
} : module === 'emailTemplates' ? {
  templateSaveAudit: `SELECT a.action, a.entity_type, a.entity_id,
      JSON_UNQUOTE(JSON_EXTRACT(a.new_values, '$.subject')) AS subject,
      a.conference_id = c.id AS scoped
    FROM audit_logs a JOIN conferences c ON c.id = a.conference_id
    WHERE c.slug = 'e2e-conf' AND a.action = 'email_template.save' AND a.entity_id = 'account_created'
      AND JSON_UNQUOTE(JSON_EXTRACT(a.new_values, '$.subject')) LIKE ? ORDER BY a.occurred_at, a.id`,
} : module === 'me' ? {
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
} : module === 'submissionMetadata' ? {
  submissions: `SELECT s.title, s.status, s.keywords, s.presentation_preference, s.submission_code,
    s.deleted_at IS NOT NULL AS removed, s.submitted_at IS NOT NULL AS submitted, s.withdrawn_at IS NOT NULL AS withdrawn
    FROM submissions s JOIN conferences c ON s.conference_id = c.id WHERE c.slug LIKE ? ORDER BY s.title`,
  submissionAuthors: `SELECT s.title, a.email, a.author_order, a.is_corresponding, a.user_id = s.created_by AS creator
    FROM submission_authors a JOIN submissions s ON s.id = a.submission_id JOIN conferences c ON s.conference_id = c.id
    WHERE c.slug LIKE ? ORDER BY s.title, a.author_order`,
  submissionHistory: `SELECT s.title, h.from_status, h.to_status, h.reason, h.changed_by = s.created_by AS correct_actor
    FROM submission_status_history h JOIN submissions s ON h.submission_id = s.id JOIN conferences c ON s.conference_id = c.id
    WHERE c.slug LIKE ? ORDER BY s.title, h.id`,
  submissionAudit: `SELECT a.action, a.entity_type, a.new_values FROM audit_logs a
    JOIN conferences c ON a.conference_id = c.id WHERE c.slug LIKE ? AND a.action LIKE 'submission.%' ORDER BY a.occurred_at, a.action`,
  submissionEmail: `SELECT e.subject, e.template_data, e.status FROM email_logs e
    JOIN conferences c ON e.conference_id = c.id WHERE c.slug LIKE ? AND e.template_key = 'submission_received'`,
  submissionNotification: `SELECT n.title, n.body, n.link_path FROM notifications n
    JOIN conferences c ON n.conference_id = c.id WHERE c.slug LIKE ? AND n.title = 'Submission received'`,
  submissionCounter: `SELECT x.current_value FROM conference_counters x
    JOIN conferences c ON x.conference_id = c.id WHERE c.slug LIKE ? AND x.counter_key = 'submission'`,
} : module === 'submissionFiles' ? {
  submissionFiles: `SELECT f.file_kind, f.version, f.status, f.original_filename, f.mime_type,
      f.size_bytes, f.checksum_sha256, f.storage_path
    FROM submission_files f JOIN submissions s ON s.id = f.submission_id
    JOIN conferences c ON c.id = s.conference_id WHERE c.slug LIKE ? ORDER BY f.file_kind, f.version`,
  submissionFileAudit: `SELECT a.action, a.entity_type, JSON_EXTRACT(a.new_values, '$.file_kind') AS file_kind,
      JSON_EXTRACT(a.new_values, '$.version') AS version
    FROM audit_logs a JOIN conferences c ON c.id = a.conference_id
    WHERE c.slug LIKE ? AND a.action = 'submission.file.upload' ORDER BY a.occurred_at, a.id`,
} : module === 'reviewAssignments' ? {
  assignments: `SELECT ra.status, ra.round, u.email AS reviewer, s.status AS submission_status,
      ra.assigned_by IS NOT NULL AS has_assigner, ra.due_at
    FROM review_assignments ra JOIN submissions s ON s.id = ra.submission_id
    JOIN users u ON u.id = ra.reviewer_id JOIN conferences c ON c.id = ra.conference_id
    WHERE c.slug LIKE ? ORDER BY ra.assigned_at`,
  assignmentAudit: `SELECT a.action, a.entity_type, JSON_EXTRACT(a.new_values, '$.submission_id') AS submission_id,
      JSON_EXTRACT(a.new_values, '$.reviewer_id') AS reviewer_id, a.conference_id = c.id AS scoped
    FROM audit_logs a JOIN conferences c ON c.id = a.conference_id
    WHERE c.slug LIKE ? AND a.action = 'review.assign' ORDER BY a.occurred_at`,
  assignmentEmails: `SELECT e.recipient_email, e.template_key, e.status, e.entity_type
    FROM email_logs e JOIN conferences c ON c.id = e.conference_id
    WHERE c.slug LIKE ? AND e.template_key = 'review_assigned' ORDER BY e.queued_at`,
  assignmentNotifications: `SELECT n.type, n.title, n.entity_type, n.link_path
    FROM notifications n JOIN conferences c ON c.id = n.conference_id
    WHERE c.slug LIKE ? AND n.title = 'New review assignment' ORDER BY n.created_at`,
  conflicts: `SELECT coi.source, coi.reason, u.email FROM conflicts_of_interest coi
    JOIN users u ON u.id = coi.user_id JOIN submissions s ON s.id = coi.submission_id
    JOIN conferences c ON c.id = s.conference_id WHERE c.slug LIKE ? AND coi.source = 'manager_flagged'`,
} : module === 'reviewPortal' ? {
  bids: `SELECT b.preference,u.email,c.slug FROM review_bids b JOIN users u ON u.id=b.reviewer_id JOIN conferences c ON c.id=b.conference_id WHERE c.slug LIKE ? ORDER BY u.email`,
  assignments: `SELECT ra.status,ra.round,u.email AS reviewer,s.status AS submission_status,ra.assigned_by IS NOT NULL AS has_assigner
    FROM review_assignments ra JOIN users u ON u.id=ra.reviewer_id JOIN submissions s ON s.id=ra.submission_id
    JOIN conferences c ON c.id=ra.conference_id WHERE c.slug LIKE ? ORDER BY u.email`,
  reviews: `SELECT r.status,r.recommendation,r.overall_score,r.comments_to_author,u.email AS reviewer FROM reviews r JOIN review_assignments ra ON ra.id=r.assignment_id
    JOIN users u ON u.id=ra.reviewer_id JOIN conferences c ON c.id=ra.conference_id WHERE c.slug LIKE ? ORDER BY u.email`,
  audit: `SELECT a.action,a.entity_type,a.conference_id=c.id AS scoped FROM audit_logs a JOIN conferences c ON c.id=a.conference_id
    WHERE c.slug LIKE ? AND a.action LIKE 'review.%' ORDER BY a.occurred_at,a.action`,
  email: `SELECT e.template_key,e.status,e.entity_type,e.recipient_email FROM email_logs e JOIN conferences c ON c.id=e.conference_id
    WHERE c.slug LIKE ? AND e.template_key IN ('review_assigned','review_reminder','review_overdue') ORDER BY e.queued_at,e.template_key`,
  reminders: `SELECT rr.kind,u.email FROM review_reminders rr JOIN review_assignments ra ON ra.id=rr.assignment_id JOIN users u ON u.id=ra.reviewer_id
    JOIN conferences c ON c.id=ra.conference_id WHERE c.slug LIKE ? ORDER BY rr.kind`,
} : module === 'announcementJobs' ? {
  announcements: `SELECT a.title,a.body,a.audience,a.status,a.send_email FROM announcements a
    JOIN conferences c ON c.id=a.conference_id WHERE c.slug LIKE ? ORDER BY a.title`,
  audit: `SELECT a.action,a.entity_type,a.old_values,a.new_values,a.actor_user_id IS NULL AS system_actor,a.conference_id=c.id AS scoped
    FROM audit_logs a JOIN conferences c ON c.id=a.conference_id WHERE c.slug LIKE ? AND a.action='announcement.publish_scheduled'`,
  notifications: `SELECT n.type,n.title,n.body,n.link_path,n.entity_type,u.email AS recipient,n.conference_id=c.id AS scoped
    FROM notifications n JOIN conferences c ON c.id=n.conference_id JOIN users u ON u.id=n.user_id
    WHERE c.slug LIKE ? AND n.entity_type='announcements'`,
  email: `SELECT e.template_key,e.recipient_email,e.subject,e.template_data,e.status,e.entity_type,e.conference_id=c.id AS scoped
    FROM email_logs e JOIN conferences c ON c.id=e.conference_id WHERE c.slug LIKE ? AND e.template_key='announcement'`,
} : module === 'announcements' ? {
  announcements: `SELECT a.title,a.body,a.audience,a.status,a.publish_at,a.send_email,u.email AS creator
    FROM announcements a JOIN conferences c ON c.id=a.conference_id LEFT JOIN users u ON u.id=a.created_by
    WHERE c.slug LIKE ? ORDER BY a.title`,
  announcementAudit: `SELECT a.action,a.entity_type,JSON_REMOVE(a.old_values,'$.id','$.created_at','$.updated_at') AS old_values,a.new_values,a.conference_id=c.id AS scoped
    FROM audit_logs a JOIN conferences c ON c.id=a.conference_id
    WHERE c.slug LIKE ? AND a.entity_type='announcements' ORDER BY a.occurred_at,a.id`,
  announcementNotifications: `SELECT n.type,n.title,n.body,n.link_path,u.email AS recipient,n.entity_type,n.conference_id=c.id AS scoped
    FROM notifications n JOIN conferences c ON c.id=n.conference_id JOIN users u ON u.id=n.user_id
    WHERE c.slug LIKE ? AND n.entity_type='announcements' ORDER BY n.created_at,n.id`,
  announcementEmails: `SELECT e.template_key,e.recipient_email,e.subject,e.template_data,e.status,e.entity_type,e.conference_id=c.id AS scoped
    FROM email_logs e JOIN conferences c ON c.id=e.conference_id
    WHERE c.slug LIKE ? AND e.template_key='announcement' ORDER BY e.queued_at,e.id`,
} : module === 'scheduleResources' ? {
  rooms: `SELECT r.name,r.room_number,r.building,r.floor,r.capacity,r.equipment,r.description,r.status FROM rooms r JOIN conferences c ON c.id=r.conference_id WHERE c.slug LIKE ? ORDER BY r.name`,
  roomAudit: `SELECT a.action,a.entity_type,a.old_values,a.new_values,a.conference_id=c.id AS scoped FROM audit_logs a JOIN conferences c ON c.id=a.conference_id WHERE c.slug LIKE ? AND a.action LIKE 'room.%' ORDER BY a.occurred_at,a.action`,
  slots: `SELECT sl.label,sl.starts_at,sl.ends_at FROM schedule_slots sl JOIN conferences c ON c.id=sl.conference_id WHERE c.slug LIKE ? ORDER BY sl.starts_at`,
  slotAudit: `SELECT a.action,a.entity_type,a.old_values,a.new_values,a.conference_id=c.id AS scoped FROM audit_logs a JOIN conferences c ON c.id=a.conference_id WHERE c.slug LIKE ? AND a.action LIKE 'schedule_slot.%' ORDER BY a.occurred_at,a.action`,
  sessions: `SELECT s.title,s.session_type,s.status,s.delivery_mode,s.online_url,s.track_id,s.room_id,s.slot_id FROM conference_sessions s JOIN conferences c ON c.id=s.conference_id WHERE c.slug LIKE ? ORDER BY s.created_at`,
  sessionAudit: `SELECT a.action,a.entity_type,a.old_values,a.new_values,a.conference_id=c.id AS scoped FROM audit_logs a JOIN conferences c ON c.id=a.conference_id WHERE c.slug LIKE ? AND a.action IN ('session.create','session.update','session.delete') ORDER BY a.occurred_at,a.id`,
  chairs: `SELECT sc.chair_role,u.email FROM session_chairs sc JOIN conference_sessions s ON s.id=sc.session_id JOIN conferences c ON c.id=s.conference_id JOIN users u ON u.id=sc.user_id WHERE c.slug LIKE ?`,
  chairAudit: `SELECT a.action,a.entity_type,a.old_values,a.new_values,a.conference_id=c.id AS scoped FROM audit_logs a JOIN conferences c ON c.id=a.conference_id WHERE c.slug LIKE ? AND a.action IN ('session.assign_chair','session.remove_chair') ORDER BY a.occurred_at,a.action`,
  scheduleEmails: `SELECT e.template_key,e.status,e.recipient_email,e.template_data,e.conference_id=c.id AS scoped FROM email_logs e JOIN conferences c ON c.id=e.conference_id WHERE c.slug LIKE ? AND e.template_key='schedule_changed' ORDER BY e.queued_at`,
  scheduleNotifications: `SELECT n.type,n.title,n.body,n.link_path,n.entity_type,u.email,n.conference_id=c.id AS scoped FROM notifications n JOIN conferences c ON c.id=n.conference_id JOIN users u ON u.id=n.user_id WHERE c.slug LIKE ? AND n.title IN ('Schedule change','Schedule changed','Session cancelled') ORDER BY n.title,u.email`,
  scheduleChanges: `SELECT sc.change_kinds,sc.summary,sc.emailed_at IS NULL AS pending,c.id=sc.conference_id AS scoped FROM schedule_changes sc JOIN conferences c ON c.id=sc.conference_id WHERE c.slug LIKE ? ORDER BY sc.created_at`,
  agenda: `SELECT ai.user_id=u.id AS correct_user,s.status FROM agenda_items ai JOIN conferences c ON c.id=ai.conference_id JOIN users u ON u.id=ai.user_id JOIN conference_sessions s ON s.id=ai.session_id WHERE c.slug LIKE ?`,
  agendaFeed: `SELECT LENGTH(t.token) AS token_length,t.token REGEXP '^[0-9a-f]{64}$' AS valid_token FROM agenda_feed_tokens t JOIN conferences c ON c.id=t.conference_id WHERE c.slug LIKE ?`,
  agendaAudit: `SELECT a.action,a.entity_type,a.entity_id=u.id AS correct_user,a.conference_id=c.id AS scoped FROM audit_logs a JOIN conferences c ON c.id=a.conference_id JOIN users u ON u.id=a.actor_user_id WHERE c.slug LIKE ? AND a.action='agenda.feed_reset'`,
  timerDefaults: `SELECT cs.timer_talk_minutes,cs.timer_qa_minutes FROM conference_settings cs JOIN conferences c ON c.id=cs.conference_id WHERE c.slug LIKE ?`,
  timerAudit: `SELECT a.action,a.entity_type,a.old_values,a.new_values,a.conference_id=c.id AS scoped FROM audit_logs a JOIN conferences c ON c.id=a.conference_id WHERE c.slug LIKE ? AND a.action IN ('timer.defaults_update','timer.session_update') ORDER BY a.occurred_at,a.action`,
  speakers: `SELECT sp.full_name,sp.speaker_type,sp.is_public FROM conference_speakers sp JOIN conferences c ON c.id=sp.conference_id WHERE c.slug LIKE ?`,
  speakerAudit: `SELECT a.action,a.entity_type,a.new_values,a.conference_id=c.id AS scoped FROM audit_logs a JOIN conferences c ON c.id=a.conference_id WHERE c.slug LIKE ? AND a.action='speaker.create'`,
  presentations: `SELECT COALESCE(sub.title,p.title) AS title,p.status,p.presentation_order,p.starts_at,p.ends_at,sp.full_name AS speaker FROM presentations p JOIN conferences c ON c.id=p.conference_id LEFT JOIN submissions sub ON sub.id=p.submission_id LEFT JOIN conference_speakers sp ON sp.id=p.speaker_id WHERE c.slug LIKE ? ORDER BY p.title`,
  presentationAudit: `SELECT a.action,a.entity_type,a.old_values,a.new_values,a.conference_id=c.id AS scoped FROM audit_logs a JOIN conferences c ON c.id=a.conference_id WHERE c.slug LIKE ? AND a.action IN ('presentation.add_paper','presentation.add_speaker','presentation.mark','presentation.remove','presentation.reorder') ORDER BY a.action,COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.new_values,'$.title')),JSON_UNQUOTE(JSON_EXTRACT(a.old_values,'$.title')),'')`,
  paper: `SELECT s.title,s.status FROM submissions s JOIN conferences c ON c.id=s.conference_id WHERE c.slug LIKE ? AND s.title = 'Contract Schedule Paper Fixture'`,
  paperHistory: `SELECT h.from_status,h.to_status,h.reason,h.changed_by=u.id AS correct_actor FROM submission_status_history h JOIN submissions s ON s.id=h.submission_id JOIN conferences c ON c.id=s.conference_id JOIN users u ON u.id=h.changed_by WHERE c.slug LIKE ? AND s.title = 'Contract Schedule Paper Fixture' ORDER BY h.changed_at`,
  presentationEmail: `SELECT e.template_key,e.status,e.recipient_email,e.entity_type FROM email_logs e JOIN conferences c ON c.id=e.conference_id WHERE c.slug LIKE ? AND e.template_key='presentation_scheduled'`,
  presentationNotification: `SELECT n.type,n.title,n.body,n.conference_id=c.id AS scoped FROM notifications n JOIN conferences c ON c.id=n.conference_id WHERE c.slug LIKE ? AND n.title='Your presentation is scheduled'`,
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

// JSON object member order is not a database effect; compare nested JSON structurally while
// retaining row and array order, which can be observable to callers.
const canonical = (v) => Array.isArray(v) ? v.map(canonical) : v && typeof v === 'object'
  ? Object.fromEntries(Object.keys(v).sort().map((key) => [key, canonical(v[key])]))
  : v

let bad = 0
for (const [name, sql] of Object.entries(QUERIES)) {
  const [a] = await db.query(sql, [`%${nodeRun}%`])
  const [b] = await db.query(sql, [`%${phpRun}%`])
  if (module === 'submissionFiles' && name === 'submissionFiles') {
    const publicFields = (rows) => rows.map(({ file_kind, version, status, original_filename, mime_type }) =>
      ({ file_kind, version, status, original_filename, mime_type }))
    const safeStorageCheck = (rows, root) => rows.length === 3 && rows.every((row) => {
      const relative = row.storage_path
      if (typeof relative !== 'string' || relative.includes('..') || relative.includes('\\') || relative.startsWith('/')) return false
      const absolute = path.resolve(root, 'private', ...relative.split('/'))
      if (!absolute.startsWith(path.resolve(root, 'private') + path.sep)) return false
      if (!fs.existsSync(absolute)) return false
      const bytes = fs.readFileSync(absolute)
      return bytes.length === Number(row.size_bytes) && require('node:crypto').createHash('sha256').update(bytes).digest('hex') === row.checksum_sha256
    })
    const nodeRoot = path.resolve(rootDir, 'backend-php/storage-node-contract')
    const phpRoot = path.resolve(phpDir, 'storage-files')
    const nodeValid = safeStorageCheck(a, nodeRoot)
    const phpValid = safeStorageCheck(b, phpRoot)
    const rowParity = JSON.stringify(publicFields(a)) === JSON.stringify(publicFields(b))
    if (!rowParity || !nodeValid || !phpValid) {
      bad++
      console.log(`DIFF ${name} (metadata parity=${rowParity}, Node storage integrity=${nodeValid}, PHP storage integrity=${phpValid})`)
    } else console.log(`ok   ${name} (${a.length} rows; both storage copies match their size and SHA-256)`)
    continue
  }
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
  const [x, y] = [norm(canonical(a), nodeRun), norm(canonical(b), phpRun)]
  const missingEffects = (module === 'me' && a.length === 0)
    || (module === 'registrationBadgeFlow' && a.length !== { categories: 1, registration: 1, counter: 1, membership: 2, email: 1, audit: 2 }[name])
    || (module === 'registrationBadgeFlow' && name === 'registration' && (a[0]?.status !== 'confirmed' || Number(a[0]?.amount_due) !== 0 || Number(a[0]?.no_fee) !== 1 || a[0]?.sequence !== '0001' || Number(a[0]?.code_matches) !== 1 || Number(a[0]?.default_category) !== 1))
    || (module === 'registrationBadgeFlow' && name === 'counter' && Number(a[0]?.current_value) !== 1)
    || (module === 'registrationBadgeFlow' && name === 'membership' && a.some((row) => row.status !== 'active'))
    || (module === 'registrationBadgeFlow' && name === 'email' && (a[0]?.status !== 'queued' || a[0]?.entity_type !== 'registrations' || Number(a[0]?.scoped) !== 1 || Number(a[0]?.linked) !== 1))
    || (module === 'registrationBadgeFlow' && name === 'audit' && a.some((row) => Number(row.scoped) !== 1 || Number(row.correct_actor) !== 1))
    || (module === 'feedback' && a.length !== { survey: 1, questions: 8, response: 1, invitations: 1, email: 1, audit: 3 }[name])
    || (module === 'feedback' && name === 'survey' && (Number(a[0]?.correct_creator) !== 1 || Number(a[0]?.is_open) !== 1))
    || (module === 'feedback' && name === 'response' && (Number(a[0]?.is_anonymous) !== 1 || Number(a[0]?.has_private_actor) !== 1 || Number(a[0]?.scoped) !== 1 || Number(a[0]?.answer_count) !== 4))
    || (module === 'feedback' && name === 'invitations' && Number(a[0]?.invitations) !== 1)
    || (module === 'feedback' && name === 'email' && (a[0]?.status !== 'queued' || a[0]?.entity_type !== 'feedback_surveys' || Number(a[0]?.scoped) !== 1 || Number(a[0]?.subject_has_conference_code) !== 1))
    || (module === 'feedback' && name === 'audit' && a.some((row) => Number(row.scoped) !== 1 || Number(row.convenor_actor) !== 1))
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
    || (module === 'submissionMetadata' && a.length !== { submissions: 2, submissionAuthors: 2,
      submissionHistory: 4, submissionAudit: 9, submissionEmail: 1, submissionNotification: 1, submissionCounter: 1 }[name])
    || (module === 'submissionFiles' && a.length !== { submissionFiles: 5, submissionFileAudit: 5 }[name])
    || (module === 'reviewAssignments' && a.length !== { assignments: 1, assignmentAudit: 1,
      assignmentEmails: 1, assignmentNotifications: 1, conflicts: 1 }[name])
    || (module === 'reviewPortal' && a.length !== { bids: 1, assignments: 1, reviews: 1, audit: 6, email: 3, reminders: 1 }[name])
    || (module === 'scheduleResources' && a.length !== { rooms: 2, roomAudit: 5, slots: 0, slotAudit: 5, sessions: 1, sessionAudit: 6,
      chairs: 0, chairAudit: 3, scheduleEmails: 2, scheduleNotifications: 4, scheduleChanges: 1, agenda: 0, agendaFeed: 1, agendaAudit: 1,
      timerDefaults: 1, timerAudit: 2, speakers: 1, speakerAudit: 1, presentations: 3, presentationAudit: 7,
      paper: 1, paperHistory: 3, presentationEmail: 1, presentationNotification: 1 }[name])
    || (module === 'announcements' && a.length !== { announcements: 3, announcementAudit: 10,
      announcementNotifications: 3, announcementEmails: 1 }[name])
    || (module === 'emailTemplates' && (a.length !== 1 || a[0]?.action !== 'email_template.save'
      || a[0]?.entity_type !== 'email_templates' || a[0]?.entity_id !== 'account_created' || Number(a[0]?.scoped) !== 1))
    || (module === 'announcementJobs' && a.length !== { announcements: 1, audit: 1, notifications: 1, email: 1 }[name])
    || (module === 'announcementJobs' && name === 'audit' && (Number(a[0]?.system_actor) !== 1 || Number(a[0]?.scoped) !== 1))
    || (module === 'announcementJobs' && name === 'notifications' && Number(a[0]?.scoped) !== 1)
    || (module === 'announcementJobs' && name === 'email' && (a[0]?.status !== 'queued' || Number(a[0]?.scoped) !== 1))
    || (module === 'scheduleResources' && name === 'presentations' && (a.find((row) => row.title === 'Synthetic second talk')?.status !== 'cancelled'
      || a.find((row) => row.title === 'Contract Schedule Paper Fixture')?.status !== 'cancelled'
      || a.find((row) => row.title === 'Synthetic timed talk')?.presentation_order !== 3))
    || (module === 'scheduleResources' && name === 'paper' && (a[0]?.status !== 'accepted'))
    || (module === 'scheduleResources' && name === 'scheduleNotifications' && (!a.some((row) => row.email === `contract-attendee-confirmed-${nodeRun}@example.com`)
      || a.some((row) => row.email === `contract-attendee-pending-${nodeRun}@example.com`)))
    || (module === 'scheduleResources' && name === 'scheduleChanges' && (JSON.stringify(a[0]?.change_kinds) !== '["time"]'
      || a[0]?.pending !== 1))
    || (module === 'scheduleResources' && name === 'agendaFeed' && a.some((row) => row.token_length !== 64 || Number(row.valid_token) !== 1))
    || (name === 'settingsAudit' && (a.length !== 1 || Number(a[0].correct_updater) !== 1
      || JSON.stringify(a[0].new_values) !== JSON.stringify(a[0].setting_value)))
  if (x !== y || missingEffects) {
    bad++
    console.log(`DIFF ${name}\n  node: ${x}\n  php : ${y}`)
  } else console.log(`ok   ${name} (${a.length} rows)`)
}
await db.end()
process.exit(bad ? 1 : 0)
