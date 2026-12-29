import type { PoolConnection } from 'mysql2/promise'
import { pool } from '../../db/pool.js'
import { withTransaction } from '../../db/withTransaction.js'
import { insertAuditLog, type AuditContext } from '../../utils/audit.js'
import { generateUrlSafeToken } from '../../utils/crypto.js'
import { localDateKey } from '../../utils/timezone.js'
import { notifyUser } from '../../utils/notifications.js'
import { canManageSessionAttendance } from '../schedule/service.js'
import { isWindowOpen, loadDeadlineWindow } from '../submissions/service.js'
import { assertConferencePermission } from '../../middleware/auth.js'
import { getConferencePermissions, isPlatformAdmin } from '../auth/service.js'
import { BadRequestError, ConflictError, ForbiddenError, NotFoundError } from '../../utils/errors.js'
import type { RegistrationCategoryInput } from './validation.js'
import { AMOUNT_PAID_SQL, currentFeesByCategory, priceForNewRegistration, pricedCategoryIds, type CurrentFee } from './fees.service.js'
import { csvCell } from '../../utils/csv.js'
import { queueTicketEmail } from '../audience/ticket.js'
import { assertConferenceNotEnded } from '../../utils/conferenceEnded.js'
import { queueRegistrationConfirmedEmail } from './receipts.js'

/** changes-nov2, Part 6: the receipt columns (never receipt_path itself). */
const RECEIPT_COLUMNS_SQL = `r.receipt_path IS NOT NULL AS has_receipt, r.receipt_original_name, r.receipt_mime_type, r.receipt_amount,
            r.receipt_paid_on, r.receipt_reference, r.receipt_uploaded_at, r.rejection_reason, r.rejected_at`

function isDuplicateKeyError(err: unknown): boolean {
  return Boolean(err && typeof err === 'object' && (err as { code?: string }).code === 'ER_DUP_ENTRY')
}

// -----------------------------------------------------------------------
// Registration categories
// -----------------------------------------------------------------------

export type CategoryRow = {
  id: string
  code: string
  name: string
  description: string | null
  is_active: boolean
  display_order: number
  /** The price right now (null = free, or no price covers today - see `priced`). */
  current_fee: Omit<CurrentFee, 'id'> | null
  /** True when the category has any active price; with current_fee null that means "not on sale today". */
  priced: boolean
}

/** Auto-creates a single "general" category the first time anyone looks to register, if the conference has none yet. */
async function ensureAtLeastOneCategory(conn: PoolConnection, conferenceId: string): Promise<void> {
  const [rows] = await conn.query('SELECT 1 FROM registration_categories WHERE conference_id = ? LIMIT 1', [
    conferenceId,
  ])
  if ((rows as unknown[]).length > 0) return
  await conn.query(
    `INSERT INTO registration_categories (conference_id, code, name, description, is_active, display_order)
     VALUES (?, 'general', 'General', NULL, TRUE, 0)`,
    [conferenceId],
  )
}

export async function listCategories(conferenceId: string): Promise<CategoryRow[]> {
  const categories = await withTransaction(null, async (conn) => {
    await ensureAtLeastOneCategory(conn, conferenceId)
    const [rows] = await conn.query(
      `SELECT id, code, name, description, is_active, display_order FROM registration_categories
       WHERE conference_id = ? ORDER BY display_order, name`,
      [conferenceId],
    )
    return rows as Array<Omit<CategoryRow, 'current_fee' | 'priced'>>
  })
  const [fees, priced] = await Promise.all([currentFeesByCategory(conferenceId), pricedCategoryIds(conferenceId)])
  return categories.map((c) => {
    const fee = fees.get(c.id)
    return {
      ...c,
      current_fee: fee ? { amount: fee.amount, currency: fee.currency, fee_type: fee.fee_type, valid_until: fee.valid_until } : null,
      priced: priced.has(c.id),
    }
  })
}

export type PublicRegistrationOptions = {
  /** True while the Key dates "Participant registration" window is open (no window set = closed, as for POST my-registration). */
  open: boolean
  opens_at: string | null
  closes_at: string | null
  categories: Array<Pick<CategoryRow, 'id' | 'name' | 'description' | 'current_fee' | 'priced'>>
}

/**
 * What the public "Sign up as Audience" form needs before anyone has an account: whether
 * registration is open (Key dates) and the ACTIVE categories with today's price. Only for a
 * published, non-deleted conference; null otherwise (the route answers 404).
 */
export async function getPublicRegistrationOptions(conferenceId: string): Promise<PublicRegistrationOptions | null> {
  const [confRows] = await pool.query(
    `SELECT id FROM conferences WHERE id = ? AND deleted_at IS NULL AND status <> 'draft' LIMIT 1`,
    [conferenceId],
  )
  if ((confRows as unknown[]).length === 0) return null
  const window = await loadDeadlineWindow(conferenceId, 'registration')
  const categories = (await listCategories(conferenceId))
    .filter((c) => c.is_active)
    .map(({ id, name, description, current_fee, priced }) => ({ id, name, description, current_fee, priced }))
  return {
    open: isWindowOpen(window),
    opens_at: window ? toIso(window.opens_at) : null,
    closes_at: window?.closes_at ? toIso(window.closes_at) : null,
    categories,
  }
}

function toIso(value: unknown): string | null {
  if (value == null) return null
  const d = value instanceof Date ? value : new Date(String(value))
  return Number.isNaN(d.getTime()) ? null : d.toISOString()
}

export async function createCategory(
  actorUserId: string,
  conferenceId: string,
  input: RegistrationCategoryInput,
  ctx: AuditContext = {},
): Promise<{ id: string }> {
  return withTransaction(actorUserId, async (conn) => {
    try {
      await conn.query(
        `INSERT INTO registration_categories (conference_id, code, name, description, is_active, display_order)
         VALUES (?, ?, ?, ?, ?, ?)`,
        [conferenceId, input.code, input.name, input.description ?? null, input.is_active, input.display_order],
      )
    } catch (err) {
      if (isDuplicateKeyError(err)) {
        throw new BadRequestError('A category with this code already exists.')
      }
      throw err
    }
    const [rows] = await conn.query(
      'SELECT id FROM registration_categories WHERE conference_id = ? AND code = ? LIMIT 1',
      [conferenceId, input.code],
    )
    const id = (rows as Array<{ id: string }>)[0]?.id
    if (!id) throw new Error('Could not create this category.')

    await insertAuditLog(conn, {
      actorUserId,
      conferenceId,
      action: 'registration_category.create',
      entityType: 'registration_categories',
      entityId: id,
      newValues: input,
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
    return { id }
  })
}

export async function updateCategory(
  actorUserId: string,
  conferenceId: string,
  categoryId: string,
  input: RegistrationCategoryInput,
  ctx: AuditContext = {},
): Promise<void> {
  await withTransaction(actorUserId, async (conn) => {
    const [rows] = await conn.query(
      `SELECT id, code, name, description, is_active, display_order FROM registration_categories
       WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE`,
      [categoryId, conferenceId],
    )
    const current = (rows as CategoryRow[])[0]
    if (!current) throw new NotFoundError('This category does not exist.')

    try {
      await conn.query(
        `UPDATE registration_categories SET code = ?, name = ?, description = ?, is_active = ?, display_order = ?
         WHERE id = ?`,
        [input.code, input.name, input.description ?? null, input.is_active, input.display_order, categoryId],
      )
    } catch (err) {
      if (isDuplicateKeyError(err)) {
        throw new BadRequestError('A category with this code already exists.')
      }
      throw err
    }

    await insertAuditLog(conn, {
      actorUserId,
      conferenceId,
      action: 'registration_category.update',
      entityType: 'registration_categories',
      entityId: categoryId,
      oldValues: current,
      newValues: input,
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
  })
}

// -----------------------------------------------------------------------
// Registering to attend
// -----------------------------------------------------------------------

export type MyRegistrationRow = {
  id: string
  registration_number: string
  status: 'pending' | 'confirmed' | 'waitlisted' | 'cancelled'
  category_name: string
  amount_due: string
  amount_paid: string
  currency: string
  registered_at: string
  // changes-nov2, Part 6: payment receipt
  has_receipt: number | boolean
  receipt_original_name: string | null
  receipt_amount: string | null
  receipt_paid_on: string | null
  receipt_reference: string | null
  receipt_uploaded_at: string | null
  rejection_reason: string | null
  rejected_at: string | null
}

export async function getMyRegistration(conferenceId: string, userId: string): Promise<MyRegistrationRow | null> {
  const [rows] = await pool.query(
    `SELECT r.id, r.registration_number, r.status, r.amount_due, ${AMOUNT_PAID_SQL} AS amount_paid, r.currency, r.registered_at,
            c.name AS category_name, ${RECEIPT_COLUMNS_SQL}
     FROM registrations r JOIN registration_categories c ON c.id = r.category_id
     WHERE r.conference_id = ? AND r.user_id = ? AND r.status <> 'cancelled'
     ORDER BY r.registered_at DESC LIMIT 1`,
    [conferenceId, userId],
  )
  return (rows as MyRegistrationRow[])[0] ?? null
}

/** The raw qr_token, used only to build the QR image — never serialised into a JSON response.
 *  changes-nov2, Part 6: only a confirmed registration has a usable QR. */
export async function getMyRegistrationQrToken(conferenceId: string, userId: string): Promise<string | null> {
  const [rows] = await pool.query(
    `SELECT qr_token FROM registrations WHERE conference_id = ? AND user_id = ? AND status = 'confirmed'
     ORDER BY registered_at DESC LIMIT 1`,
    [conferenceId, userId],
  )
  return (rows as Array<{ qr_token: string }>)[0]?.qr_token ?? null
}

export type NewRegistration = { id: string; registration_number: string; status: string; amount_due: number; currency: string }

export async function register(
  conferenceId: string,
  userId: string,
  categoryId: string,
  ctx: AuditContext = {},
): Promise<NewRegistration> {
  return withTransaction(userId, (conn) => registerInTransaction(conn, conferenceId, userId, categoryId, ctx))
}

/**
 * Gives `userId` the Audience role ('attendee') in this conference, active at once (no
 * approval). Never reactivates a membership the organisers removed: their decision stands.
 * Returns true when a new membership was created.
 */
export async function ensureAudienceMembership(
  conn: PoolConnection,
  conferenceId: string,
  userId: string,
  ctx: AuditContext = {},
  source: 'registration' | 'signup' = 'registration',
): Promise<boolean> {
  const [result] = await conn.query(
    `INSERT IGNORE INTO conference_members (conference_id, user_id, role_code, status, added_by)
     VALUES (?, ?, 'attendee', 'active', ?)`,
    [conferenceId, userId, userId],
  )
  const created = (result as { affectedRows: number }).affectedRows > 0
  if (created) {
    await insertAuditLog(conn, {
      actorUserId: userId,
      conferenceId,
      action: 'member.audience_granted',
      entityType: 'users',
      entityId: userId,
      newValues: { role_code: 'attendee', status: 'active', source },
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
  }
  return created
}

/** The registration itself, inside the caller's transaction (sign-up as Audience runs it with the account creation). */
export async function registerInTransaction(
  conn: PoolConnection,
  conferenceId: string,
  userId: string,
  categoryId: string,
  ctx: AuditContext = {},
): Promise<NewRegistration> {
  {
    // Part 2 (changes-nov2): no new registration once the conference has ended. Also covers
    // "Sign up as Audience", which registers inside the account-creation transaction.
    await assertConferenceNotEnded(conn, conferenceId)
    const window = await loadDeadlineWindow(conferenceId, 'registration')
    if (!isWindowOpen(window)) {
      throw new ConflictError('Registration is not open right now.')
    }

    await ensureAtLeastOneCategory(conn, conferenceId)
    const [categoryRows] = await conn.query(
      `SELECT id FROM registration_categories WHERE id = ? AND conference_id = ? AND is_active = TRUE LIMIT 1`,
      [categoryId, conferenceId],
    )
    if ((categoryRows as unknown[]).length === 0) {
      throw new BadRequestError('Choose a valid, active registration category.')
    }

    const [confRows] = await conn.query(
      `SELECT co.code, cs.registration_requires_payment, cs.default_currency
       FROM conferences co JOIN conference_settings cs ON cs.conference_id = co.id
       WHERE co.id = ? AND co.deleted_at IS NULL LIMIT 1`,
      [conferenceId],
    )
    const conference = (confRows as Array<{ code: string; registration_requires_payment: number; default_currency: string }>)[0]
    if (!conference) throw new NotFoundError('This conference does not exist.')

    await conn.query(
      `INSERT INTO conference_counters (conference_id, counter_key, current_value) VALUES (?, 'registration', 0)
       ON DUPLICATE KEY UPDATE conference_id = conference_id`,
      [conferenceId],
    )
    const [counterRows] = await conn.query(
      `SELECT current_value FROM conference_counters WHERE conference_id = ? AND counter_key = 'registration' FOR UPDATE`,
      [conferenceId],
    )
    const next = ((counterRows as Array<{ current_value: number }>)[0]?.current_value ?? 0) + 1
    await conn.query(
      `UPDATE conference_counters SET current_value = ? WHERE conference_id = ? AND counter_key = 'registration'`,
      [next, conferenceId],
    )
    const registrationNumber = `${conference.code}-R${String(next).padStart(4, '0')}`
    const price = await priceForNewRegistration(conn, categoryId, conference.default_currency)
    // Something to pay -> wait for payment. Free -> confirmed, unless the convenor wants to
    // confirm every registration by hand (registration_requires_payment, the old behaviour).
    const status = price.amount > 0 || conference.registration_requires_payment ? 'pending' : 'confirmed'
    const qrToken = generateUrlSafeToken(48)

    try {
      await conn.query(
        `INSERT INTO registrations
           (conference_id, user_id, category_id, fee_id, registration_number, status, amount_due, currency, qr_token, confirmed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ${status === 'confirmed' ? 'NOW(3)' : 'NULL'})`,
        [conferenceId, userId, categoryId, price.feeId, registrationNumber, status, price.amount, price.currency, qrToken],
      )
    } catch (err) {
      if (isDuplicateKeyError(err)) {
        throw new ConflictError('You already have an active registration for this conference.')
      }
      throw err
    }

    const [idRows] = await conn.query('SELECT id FROM registrations WHERE registration_number = ? LIMIT 1', [
      registrationNumber,
    ])
    const id = (idRows as Array<{ id: string }>)[0]!.id

    await insertAuditLog(conn, {
      actorUserId: userId,
      conferenceId,
      action: 'registration.create',
      entityType: 'registrations',
      entityId: id,
      newValues: { category_id: categoryId, status, fee_id: price.feeId, amount_due: price.amount, currency: price.currency },
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
    // Registering makes the person a member of the conference's Audience (self-service role),
    // and the ticket (number + link to the QR page) goes out by email at once.
    await ensureAudienceMembership(conn, conferenceId, userId, ctx)
    await queueTicketEmail(conn, conferenceId, userId)
    return { id, registration_number: registrationNumber, status, amount_due: price.amount, currency: price.currency }
  }
}

export async function cancelMyRegistration(conferenceId: string, userId: string, ctx: AuditContext = {}): Promise<void> {
  await withTransaction(userId, async (conn) => {
    const [rows] = await conn.query(
      `SELECT id, status FROM registrations WHERE conference_id = ? AND user_id = ? AND status <> 'cancelled'
       ORDER BY registered_at DESC LIMIT 1 FOR UPDATE`,
      [conferenceId, userId],
    )
    const current = (rows as Array<{ id: string; status: string }>)[0]
    if (!current) throw new NotFoundError('You do not have an active registration for this conference.')

    await conn.query(`UPDATE registrations SET status = 'cancelled', cancelled_at = NOW(3) WHERE id = ?`, [current.id])
    await insertAuditLog(conn, {
      actorUserId: userId,
      conferenceId,
      action: 'registration.cancel',
      entityType: 'registrations',
      entityId: current.id,
      oldValues: { status: current.status },
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
  })
}

// -----------------------------------------------------------------------
// Convenor/manager: manage registrations
// -----------------------------------------------------------------------

export type AdminRegistrationRow = {
  id: string
  registration_number: string
  full_name: string
  email: string
  category_name: string
  status: string
  amount_due: string
  amount_paid: string
  currency: string
  registered_at: string
  /** 1 when the person holds the active Audience role here (only on the paginated list). */
  is_audience?: number | boolean
  // changes-nov2, Part 6 (only on the paginated list)
  has_receipt?: number | boolean
  receipt_original_name?: string | null
  receipt_mime_type?: string | null
  receipt_amount?: string | null
  receipt_paid_on?: string | null
  receipt_reference?: string | null
  receipt_uploaded_at?: string | null
  rejection_reason?: string | null
  rejected_at?: string | null
}

// Deliberately selects every column except qr_token — it must never appear
// in a list response (only the owner's own QR-image endpoint reads it).
const REGISTRATIONS_PAGE_SIZE = 50

export type RegistrationFilter = {
  search?: string
  status?: string
  categoryId?: string
  audience?: 'only' | 'without'
  /** changes-nov2, Part 6: payment receipt state of pending registrations. */
  payment?: 'awaiting_receipt' | 'pending_confirmation' | 'rejected'
}

function registrationWhere(conferenceId: string, filter: RegistrationFilter) {
  const conditions = ['r.conference_id = ?']
  const params: unknown[] = [conferenceId]
  if (filter.audience) {
    // "Audience" = holds the active Audience role in this conference.
    conditions.push(
      `${filter.audience === 'without' ? 'NOT ' : ''}EXISTS (SELECT 1 FROM conference_members am
         WHERE am.conference_id = r.conference_id AND am.user_id = r.user_id AND am.role_code = 'attendee' AND am.status = 'active')`,
    )
  }
  if (filter.status) {
    conditions.push('r.status = ?')
    params.push(filter.status)
  }
  if (filter.payment === 'awaiting_receipt') conditions.push(`r.status = 'pending' AND r.receipt_path IS NULL`)
  if (filter.payment === 'pending_confirmation') conditions.push(`r.status = 'pending' AND r.receipt_path IS NOT NULL AND r.rejected_at IS NULL`)
  if (filter.payment === 'rejected') conditions.push(`r.status = 'pending' AND r.rejected_at IS NOT NULL`)
  if (filter.categoryId) {
    conditions.push('r.category_id = ?')
    params.push(filter.categoryId)
  }
  if (filter.search) {
    conditions.push('(u.full_name LIKE ? OR u.email LIKE ? OR r.registration_number LIKE ?)')
    const like = `%${filter.search}%`
    params.push(like, like, like)
  }
  return { where: conditions.join(' AND '), params }
}

/** Unpaginated - only for exportRegistrationsCsv, which needs every matching row. */
async function listAllRegistrations(
  conferenceId: string,
  filter: RegistrationFilter,
): Promise<AdminRegistrationRow[]> {
  const { where, params } = registrationWhere(conferenceId, filter)
  const [rows] = await pool.query(
    `SELECT r.id, r.registration_number, u.full_name, u.email, c.name AS category_name,
            r.status, r.amount_due, ${AMOUNT_PAID_SQL} AS amount_paid, r.currency, r.registered_at
     FROM registrations r
     JOIN users u ON u.id = r.user_id
     JOIN registration_categories c ON c.id = r.category_id
     WHERE ${where}
     ORDER BY r.registered_at DESC`,
    params,
  )
  return rows as AdminRegistrationRow[]
}

export async function listRegistrations(
  conferenceId: string,
  filter: RegistrationFilter & { page?: number } = {},
): Promise<{ registrations: AdminRegistrationRow[]; page: number; page_size: number; total: number }> {
  const page = filter.page ?? 1
  const { where, params } = registrationWhere(conferenceId, filter)
  const offset = (page - 1) * REGISTRATIONS_PAGE_SIZE

  const [[rows], [countRows]] = await Promise.all([
    pool.query(
      `SELECT r.id, r.registration_number, u.full_name, u.email, c.name AS category_name,
              r.status, r.amount_due, ${AMOUNT_PAID_SQL} AS amount_paid, r.currency, r.registered_at,
              EXISTS (SELECT 1 FROM conference_members am WHERE am.conference_id = r.conference_id AND am.user_id = r.user_id
                        AND am.role_code = 'attendee' AND am.status = 'active') AS is_audience,
              u.photo_path,
              ${RECEIPT_COLUMNS_SQL}
       FROM registrations r
       JOIN users u ON u.id = r.user_id
       JOIN registration_categories c ON c.id = r.category_id
       WHERE ${where}
       ORDER BY r.registered_at DESC LIMIT ? OFFSET ?`,
      [...params, REGISTRATIONS_PAGE_SIZE, offset],
    ),
    pool.query(
      `SELECT COUNT(*) AS count FROM registrations r JOIN users u ON u.id = r.user_id WHERE ${where}`,
      params,
    ),
  ])
  const total = Number((countRows as Array<{ count: number }>)[0]?.count ?? 0)
  return { registrations: rows as AdminRegistrationRow[], page, page_size: REGISTRATIONS_PAGE_SIZE, total }
}

export async function exportRegistrationsCsv(conferenceId: string): Promise<string> {
  const rows = await listAllRegistrations(conferenceId, {})
  const header = ['Registration number', 'Name', 'Email', 'Category', 'Status', 'Amount due', 'Amount paid', 'Currency', 'Registered at']
  // csvCell quotes every cell and neutralises formula-like text (see utils/csv.ts).
  const lines = [header.map(csvCell).join(',')]
  for (const r of rows) {
    lines.push(
      [r.registration_number, r.full_name, r.email, r.category_name, r.status, r.amount_due, r.amount_paid, r.currency, r.registered_at]
        .map(csvCell)
        .join(','),
    )
  }
  return lines.join('\r\n')
}

async function loadRegistrationForAdmin(conn: PoolConnection, conferenceId: string, registrationId: string) {
  const [rows] = await conn.query(
    `SELECT r.id, r.status, r.user_id, u.full_name, u.email
     FROM registrations r JOIN users u ON u.id = r.user_id
     WHERE r.id = ? AND r.conference_id = ? LIMIT 1 FOR UPDATE`,
    [registrationId, conferenceId],
  )
  const row = (rows as Array<{ id: string; status: string; user_id: string; full_name: string; email: string }>)[0]
  if (!row) throw new NotFoundError('This registration does not exist.')
  return row
}

export async function confirmRegistration(
  actorUserId: string,
  conferenceId: string,
  registrationId: string,
  ctx: AuditContext = {},
): Promise<void> {
  await withTransaction(actorUserId, async (conn) => {
    const current = await loadRegistrationForAdmin(conn, conferenceId, registrationId)
    if (current.status !== 'pending') {
      throw new ConflictError('Only a pending registration can be confirmed.')
    }
    await conn.query(
      `UPDATE registrations SET status = 'confirmed', confirmed_at = NOW(3), rejection_reason = NULL, rejected_at = NULL, rejected_by = NULL
       WHERE id = ?`,
      [registrationId],
    )
    await notifyUser(conn, {
      userId: current.user_id,
      conferenceId,
      type: 'payment',
      title: 'Your registration is confirmed',
      body: 'Your registration has been confirmed by the organisers.',
    })
    // changes-nov2, Part 6: "Registration confirmed" email with the ticket link and QR image.
    await queueRegistrationConfirmedEmail(conn, conferenceId, registrationId)
    await insertAuditLog(conn, {
      actorUserId,
      conferenceId,
      action: 'registration.confirm',
      entityType: 'registrations',
      entityId: registrationId,
      oldValues: { status: current.status },
      newValues: { status: 'confirmed' },
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
  })
}

export async function adminCancelRegistration(
  actorUserId: string,
  conferenceId: string,
  registrationId: string,
  ctx: AuditContext = {},
): Promise<void> {
  await withTransaction(actorUserId, async (conn) => {
    const current = await loadRegistrationForAdmin(conn, conferenceId, registrationId)
    if (current.status === 'cancelled') {
      throw new ConflictError('This registration is already cancelled.')
    }
    await conn.query(`UPDATE registrations SET status = 'cancelled', cancelled_at = NOW(3) WHERE id = ?`, [
      registrationId,
    ])
    await insertAuditLog(conn, {
      actorUserId,
      conferenceId,
      action: 'registration.admin_cancel',
      entityType: 'registrations',
      entityId: registrationId,
      oldValues: { status: current.status },
      newValues: { status: 'cancelled' },
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
  })
}

// -----------------------------------------------------------------------
// Attendance (conference check-in)
// -----------------------------------------------------------------------

export type SearchableRegistrationRow = {
  id: string
  registration_number: string
  full_name: string
  email: string
  category_name: string
  status: string
}

/** For the staff manual-search check-in box — never returns qr_token. */
export async function searchRegistrations(conferenceId: string, search: string): Promise<SearchableRegistrationRow[]> {
  const like = `%${search}%`
  const [rows] = await pool.query(
    `SELECT r.id, r.registration_number, u.full_name, u.email, c.name AS category_name, r.status
     FROM registrations r
     JOIN users u ON u.id = r.user_id
     JOIN registration_categories c ON c.id = r.category_id
     WHERE r.conference_id = ? AND r.status <> 'cancelled'
       AND (u.full_name LIKE ? OR u.email LIKE ? OR r.registration_number LIKE ?)
     ORDER BY u.full_name LIMIT 20`,
    [conferenceId, like, like, like],
  )
  return rows as SearchableRegistrationRow[]
}

export type CheckinLookupResult = {
  id: string
  registration_number: string
  full_name: string
  email: string
  category_name: string
  status: 'pending' | 'confirmed' | 'waitlisted' | 'cancelled'
  already_checked_in_today: boolean
  checked_in_at: string | null
  can_confirm: boolean
}

type LookupRow = {
  id: string
  conference_id: string
  status: 'pending' | 'confirmed' | 'waitlisted' | 'cancelled'
  registration_number: string
  full_name: string
  email: string
  category_name: string
}

/**
 * Never checks anyone in — a pure read used by every tab of the check-in
 * panel (scan/upload/code) to decide what to show BEFORE committing to a
 * check-in, and by the "Verify only" toggle, which never calls the actual
 * checkin endpoints at all. Unlike checkinByQrToken/checkinByRegistrationId
 * below, this never throws for cancelled/pending/already-checked-in — those
 * are all legitimate, distinguishable outcomes the result panel renders
 * differently (amber/red), not errors. It still throws NotFoundError for a
 * genuinely unknown code/token or one that belongs to a different
 * conference, so "wrong conference" and "doesn't exist" both read as a
 * plain 404 — deliberately indistinguishable, so this endpoint never
 * confirms a ticket exists in some *other* conference.
 */
async function buildLookupResult(conferenceId: string, actorUserId: string, row: LookupRow): Promise<CheckinLookupResult> {
  const [confRows] = await pool.query('SELECT timezone FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [conferenceId])
  const timezone = (confRows as Array<{ timezone: string }>)[0]?.timezone ?? 'UTC'
  const today = localDateKey(timezone)
  const [attendanceRows] = await pool.query(
    `SELECT checked_in_at FROM conference_attendance WHERE conference_id = ? AND registration_id = ? AND attendance_date = ? LIMIT 1`,
    [conferenceId, row.id, today],
  )
  const existing = (attendanceRows as Array<{ checked_in_at: string }>)[0]

  const canConfirm =
    row.status === 'pending' &&
    ((await isPlatformAdmin(actorUserId)) || (await getConferencePermissions(actorUserId, conferenceId)).has('registration.manage'))

  return {
    id: row.id,
    registration_number: row.registration_number,
    full_name: row.full_name,
    email: row.email,
    category_name: row.category_name,
    status: row.status,
    already_checked_in_today: Boolean(existing),
    checked_in_at: existing?.checked_in_at ?? null,
    can_confirm: canConfirm,
  }
}

export async function lookupRegistrationByCode(actorUserId: string, conferenceId: string, code: string): Promise<CheckinLookupResult> {
  const normalized = code.trim().toUpperCase()
  const [rows] = await pool.query(
    `SELECT r.id, r.conference_id, r.status, r.registration_number, u.full_name, u.email, c.name AS category_name
     FROM registrations r JOIN users u ON u.id = r.user_id JOIN registration_categories c ON c.id = r.category_id
     WHERE r.conference_id = ? AND UPPER(r.registration_number) = ? LIMIT 1`,
    [conferenceId, normalized],
  )
  const row = (rows as LookupRow[])[0]
  if (!row) throw new NotFoundError('No registration found with this ticket code in this conference.')
  return buildLookupResult(conferenceId, actorUserId, row)
}

export async function lookupRegistrationByQrToken(actorUserId: string, conferenceId: string, qrToken: string): Promise<CheckinLookupResult> {
  const [rows] = await pool.query(
    `SELECT r.id, r.conference_id, r.status, r.registration_number, u.full_name, u.email, c.name AS category_name
     FROM registrations r JOIN users u ON u.id = r.user_id JOIN registration_categories c ON c.id = r.category_id
     WHERE r.qr_token = ? LIMIT 1`,
    [qrToken],
  )
  const row = (rows as LookupRow[])[0]
  if (!row || row.conference_id !== conferenceId) throw new NotFoundError('This QR code is not registered for this conference.')
  return buildLookupResult(conferenceId, actorUserId, row)
}

export type CheckinResult = { full_name: string; registration_number: string }

async function loadConferenceTimezone(conn: PoolConnection, conferenceId: string): Promise<string> {
  const [rows] = await conn.query('SELECT timezone FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [
    conferenceId,
  ])
  const timezone = (rows as Array<{ timezone: string }>)[0]?.timezone
  if (!timezone) throw new NotFoundError('This conference does not exist.')
  return timezone
}

async function performCheckin(
  actorUserId: string,
  conferenceId: string,
  registration: { id: string; conference_id: string; status: string; user_id: string; full_name: string; registration_number: string },
  method: 'qr' | 'manual',
  date: string | undefined,
  ctx: AuditContext,
): Promise<CheckinResult> {
  return withTransaction(actorUserId, async (conn) => {
    if (registration.conference_id !== conferenceId) {
      throw new BadRequestError('This registration is for a different conference.')
    }
    if (registration.status === 'cancelled') {
      throw new BadRequestError('This registration has been cancelled.')
    }
    if (registration.status !== 'confirmed') {
      throw new BadRequestError('This registration is not confirmed yet.')
    }

    const timezone = await loadConferenceTimezone(conn, conferenceId)
    const attendanceDate = date ?? localDateKey(timezone)

    try {
      await conn.query(
        `INSERT INTO conference_attendance (conference_id, registration_id, user_id, attendance_date, method, checked_in_by)
         VALUES (?, ?, ?, ?, ?, ?)`,
        [conferenceId, registration.id, registration.user_id, attendanceDate, method, actorUserId],
      )
    } catch (err) {
      if (isDuplicateKeyError(err)) {
        throw new ConflictError('Already checked in today.')
      }
      throw err
    }

    await insertAuditLog(conn, {
      actorUserId,
      conferenceId,
      action: 'attendance.check_in',
      entityType: 'conference_attendance',
      entityId: registration.id,
      newValues: { attendance_date: attendanceDate, method },
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
    return { full_name: registration.full_name, registration_number: registration.registration_number }
  })
}

export async function checkinByQrToken(
  actorUserId: string,
  conferenceId: string,
  qrToken: string,
  date: string | undefined,
  ctx: AuditContext = {},
): Promise<CheckinResult> {
  const [rows] = await pool.query(
    `SELECT r.id, r.conference_id, r.status, r.user_id, u.full_name, r.registration_number
     FROM registrations r JOIN users u ON u.id = r.user_id WHERE r.qr_token = ? LIMIT 1`,
    [qrToken],
  )
  const registration = (rows as Array<{ id: string; conference_id: string; status: string; user_id: string; full_name: string; registration_number: string }>)[0]
  if (!registration) throw new NotFoundError('This QR code is not registered for any conference.')
  return performCheckin(actorUserId, conferenceId, registration, 'qr', date, ctx)
}

export async function checkinByRegistrationId(
  actorUserId: string,
  conferenceId: string,
  registrationId: string,
  date: string | undefined,
  ctx: AuditContext = {},
): Promise<CheckinResult> {
  const [rows] = await pool.query(
    `SELECT r.id, r.conference_id, r.status, r.user_id, u.full_name, r.registration_number
     FROM registrations r JOIN users u ON u.id = r.user_id WHERE r.id = ? LIMIT 1`,
    [registrationId],
  )
  const registration = (rows as Array<{ id: string; conference_id: string; status: string; user_id: string; full_name: string; registration_number: string }>)[0]
  if (!registration) throw new NotFoundError('This registration does not exist.')
  return performCheckin(actorUserId, conferenceId, registration, 'manual', date, ctx)
}

export async function checkout(actorUserId: string, conferenceId: string, registrationId: string, ctx: AuditContext = {}): Promise<void> {
  await withTransaction(actorUserId, async (conn) => {
    const timezone = await loadConferenceTimezone(conn, conferenceId)
    const today = localDateKey(timezone)
    const [rows] = await conn.query(
      `SELECT id FROM conference_attendance WHERE conference_id = ? AND registration_id = ? AND attendance_date = ?
       AND checked_out_at IS NULL LIMIT 1 FOR UPDATE`,
      [conferenceId, registrationId, today],
    )
    const row = (rows as Array<{ id: string }>)[0]
    if (!row) throw new NotFoundError('No open check-in found for today.')
    await conn.query('UPDATE conference_attendance SET checked_out_at = NOW(3) WHERE id = ?', [row.id])
    await insertAuditLog(conn, {
      actorUserId,
      conferenceId,
      action: 'attendance.check_out',
      entityType: 'conference_attendance',
      entityId: row.id,
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
  })
}

// -----------------------------------------------------------------------
// Attendance (per-session, optional)
// -----------------------------------------------------------------------

async function assertSessionAttendanceEnabled(conn: PoolConnection, conferenceId: string): Promise<void> {
  const [rows] = await conn.query('SELECT session_attendance_enabled FROM conference_settings WHERE conference_id = ? LIMIT 1', [
    conferenceId,
  ])
  const enabled = (rows as Array<{ session_attendance_enabled: number }>)[0]?.session_attendance_enabled
  if (!enabled) throw new ConflictError('Session attendance is not enabled for this conference.')
}

/**
 * attendance.record (staff/convenor/manager), or a chair of any session in
 * this conference — chairs need to search for someone to check into their
 * own session, but don't know which registration matches until they search,
 * so this can't be scoped to one specific session the way the actual
 * check-in call below is.
 */
export async function assertCanSearchRegistrations(userId: string, conferenceId: string): Promise<void> {
  try {
    await assertConferencePermission(userId, conferenceId, 'attendance.record')
    return
  } catch {
    // fall through to the chair check below
  }
  const [rows] = await pool.query(
    `SELECT 1 FROM session_chairs sc JOIN conference_sessions cs ON cs.id = sc.session_id
     WHERE cs.conference_id = ? AND sc.user_id = ? LIMIT 1`,
    [conferenceId, userId],
  )
  if ((rows as unknown[]).length === 0) {
    throw new ForbiddenError('You do not have permission to do this.')
  }
}

/** attendance.record (staff/convenor/manager), or a chair of this specific session. */
export async function assertCanRecordSessionAttendance(userId: string, conferenceId: string, sessionId: string): Promise<void> {
  try {
    await assertConferencePermission(userId, conferenceId, 'attendance.record')
    return
  } catch {
    // fall through to the chair check below
  }
  if (!(await canManageSessionAttendance(userId, conferenceId, sessionId))) {
    throw new ForbiddenError('You do not have permission to do this.')
  }
}

async function performSessionCheckin(
  actorUserId: string,
  conferenceId: string,
  sessionId: string,
  registration: { id: string; conference_id: string; status: string; user_id: string },
  method: 'qr' | 'manual',
  ctx: AuditContext,
): Promise<{ full_name: string }> {
  return withTransaction(actorUserId, async (conn) => {
    await assertSessionAttendanceEnabled(conn, conferenceId)
    if (registration.conference_id !== conferenceId || registration.status !== 'confirmed') {
      throw new BadRequestError('This registration is not confirmed for this conference.')
    }
    const [sessionRows] = await conn.query(
      'SELECT id FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1',
      [sessionId, conferenceId],
    )
    if ((sessionRows as unknown[]).length === 0) throw new NotFoundError('This session does not exist.')

    try {
      await conn.query(
        `INSERT INTO session_attendance (conference_id, session_id, user_id, registration_id, method, recorded_by)
         VALUES (?, ?, ?, ?, ?, ?)`,
        [conferenceId, sessionId, registration.user_id, registration.id, method, actorUserId],
      )
    } catch (err) {
      if (isDuplicateKeyError(err)) {
        throw new ConflictError('Already checked in to this session.')
      }
      throw err
    }

    const [userRows] = await conn.query('SELECT full_name FROM users WHERE id = ? LIMIT 1', [registration.user_id])
    const fullName = (userRows as Array<{ full_name: string }>)[0]?.full_name ?? ''

    await insertAuditLog(conn, {
      actorUserId,
      conferenceId,
      action: 'session_attendance.check_in',
      entityType: 'session_attendance',
      entityId: sessionId,
      newValues: { registration_id: registration.id, method },
      ipAddress: ctx.ipAddress,
      userAgent: ctx.userAgent,
    })
    return { full_name: fullName }
  })
}

export async function sessionCheckinByQrToken(
  actorUserId: string,
  conferenceId: string,
  sessionId: string,
  qrToken: string,
  ctx: AuditContext = {},
): Promise<{ full_name: string }> {
  const [rows] = await pool.query(
    `SELECT id, conference_id, status, user_id FROM registrations WHERE qr_token = ? LIMIT 1`,
    [qrToken],
  )
  const registration = (rows as Array<{ id: string; conference_id: string; status: string; user_id: string }>)[0]
  if (!registration) throw new NotFoundError('This QR code is not registered for any conference.')
  return performSessionCheckin(actorUserId, conferenceId, sessionId, registration, 'qr', ctx)
}

export async function sessionCheckinByRegistrationId(
  actorUserId: string,
  conferenceId: string,
  sessionId: string,
  registrationId: string,
  ctx: AuditContext = {},
): Promise<{ full_name: string }> {
  const [rows] = await pool.query(
    `SELECT id, conference_id, status, user_id FROM registrations WHERE id = ? LIMIT 1`,
    [registrationId],
  )
  const registration = (rows as Array<{ id: string; conference_id: string; status: string; user_id: string }>)[0]
  if (!registration) throw new NotFoundError('This registration does not exist.')
  return performSessionCheckin(actorUserId, conferenceId, sessionId, registration, 'manual', ctx)
}

// -----------------------------------------------------------------------
// Dashboard
// -----------------------------------------------------------------------

export type AttendanceDashboard = {
  registered: number
  checked_in_today: number
  per_session: Array<{ session_id: string; title: string; count: number }>
}

export async function getAttendanceDashboard(conferenceId: string): Promise<AttendanceDashboard> {
  // today's date-key needs the timezone first, but once we have it the three
  // count queries below are independent of each other - run them together
  // instead of paying three sequential round trips.
  const [timezoneRows] = await pool.query('SELECT timezone FROM conferences WHERE id = ? LIMIT 1', [conferenceId])
  const timezone = (timezoneRows as Array<{ timezone: string }>)[0]?.timezone ?? 'UTC'
  const today = localDateKey(timezone)

  const [[registeredRows], [todayRows], [perSessionRows]] = await Promise.all([
    pool.query(`SELECT COUNT(*) AS n FROM registrations WHERE conference_id = ? AND status = 'confirmed'`, [
      conferenceId,
    ]),
    pool.query(`SELECT COUNT(*) AS n FROM conference_attendance WHERE conference_id = ? AND attendance_date = ?`, [
      conferenceId,
      today,
    ]),
    pool.query(
      `SELECT s.id AS session_id, s.title, COUNT(sa.id) AS n
       FROM conference_sessions s LEFT JOIN session_attendance sa ON sa.session_id = s.id
       WHERE s.conference_id = ? GROUP BY s.id, s.title ORDER BY s.starts_at`,
      [conferenceId],
    ),
  ])
  return {
    registered: Number((registeredRows as Array<{ n: number }>)[0]?.n ?? 0),
    checked_in_today: Number((todayRows as Array<{ n: number }>)[0]?.n ?? 0),
    per_session: (perSessionRows as Array<{ session_id: string; title: string; n: number }>).map((r) => ({
      session_id: r.session_id,
      title: r.title,
      count: Number(r.n),
    })),
  }
}

export type RecentCheckinRow = {
  id: string
  full_name: string
  registration_number: string
  method: 'qr' | 'manual'
  checked_in_at: string
}

/** Most recent conference-wide check-ins (not session check-ins), newest first — for the check-in desk's "recent check-ins" list. */
export async function listRecentCheckins(conferenceId: string, limit = 20): Promise<RecentCheckinRow[]> {
  const [rows] = await pool.query(
    `SELECT ca.id, u.full_name, r.registration_number, ca.method, ca.checked_in_at
     FROM conference_attendance ca
     JOIN registrations r ON r.id = ca.registration_id
     JOIN users u ON u.id = ca.user_id
     WHERE ca.conference_id = ?
     ORDER BY ca.checked_in_at DESC
     LIMIT ?`,
    [conferenceId, limit],
  )
  return rows as RecentCheckinRow[]
}
