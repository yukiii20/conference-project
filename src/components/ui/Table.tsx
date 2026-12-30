import type { ReactNode } from 'react'
import { ChevronLeftIcon, ChevronRightIcon } from './icons'
import { Skeleton } from './Spinner'
import { EmptyState } from './EmptyState'
import { useMediaQuery } from './Popover'

export interface Column<T> {
  key: string
  header: string
  render: (row: T) => ReactNode
  className?: string
}

/**
 * Generic data table matching the app's existing header/row/border style
 * (used by, e.g., SuperAdminPage's conference/user lists). Wrap any custom
 * hand-rolled <table> in <TableContainer> instead to at least share the
 * outer border/overflow/empty/loading behaviour.
 */
export function TableContainer({ children, minWidth = 640 }: { children: ReactNode; minWidth?: number }) {
  return (
    <div className="relative overflow-x-auto rounded-xl border border-border-soft bg-surface shadow-card">
      <table className="w-full text-left text-sm" style={{ minWidth }}>
        {children}
      </table>
    </div>
  )
}

export function Table<T>({
  columns,
  rows,
  rowKey,
  loading = false,
  emptyTitle = 'Nothing here yet',
  emptyMessage,
  minWidth = 640,
  mobileCards = true,
  forceCards = false,
}: {
  columns: Column<T>[]
  rows: T[]
  rowKey: (row: T) => string
  loading?: boolean
  emptyTitle?: string
  emptyMessage?: string
  minWidth?: number
  /** Below 640 px each row becomes a labelled record card instead of a sideways-scrolling table (default on). */
  mobileCards?: boolean
  forceCards?: boolean
}) {
  const phone = useMediaQuery('(max-width: 639px)')
  if (forceCards || (mobileCards && phone)) {
    return <RecordCards columns={columns} rows={rows} rowKey={rowKey} loading={loading} emptyTitle={emptyTitle} emptyMessage={emptyMessage} />
  }
  return (
    <TableContainer minWidth={minWidth}>
      <thead>
        <tr className="border-b border-border-soft bg-page-bg/70 text-xs uppercase tracking-wider text-text-muted">
          {columns.map((c) => (
            <th key={c.key} className={`px-4 py-3 font-semibold ${c.className ?? ''}`}>
              {c.header}
            </th>
          ))}
        </tr>
      </thead>
      <tbody className="divide-y divide-border-soft">
        {loading ? (
          Array.from({ length: 4 }).map((_, i) => (
            <tr key={`skeleton-${i}`}>
              {columns.map((c) => (
                <td key={c.key} className="px-4 py-3">
                  <Skeleton className="h-4 w-full max-w-[160px]" />
                </td>
              ))}
            </tr>
          ))
        ) : rows.length === 0 ? (
          <tr>
            <td colSpan={columns.length} className="px-4 py-2">
              <EmptyState title={emptyTitle} message={emptyMessage} />
            </td>
          </tr>
        ) : (
          rows.map((row) => (
            <tr key={rowKey(row)} className="transition-colors hover:bg-page-bg/60">
              {columns.map((c) => (
                <td key={c.key} className={`px-4 py-3 ${c.className ?? ''}`}>
                  {c.render(row)}
                </td>
              ))}
            </tr>
          ))
        )}
      </tbody>
    </TableContainer>
  )
}

/**
 * Phone layout of <Table>: one card per row, every column kept, each value under its column name, so nothing has to
 * be scrolled sideways or guessed. The first labelled column is the card's heading; unlabelled columns (row
 * checkboxes, action buttons) keep their place without a label.
 */
function RecordCards<T>({
  columns,
  rows,
  rowKey,
  loading,
  emptyTitle,
  emptyMessage,
}: {
  columns: Column<T>[]
  rows: T[]
  rowKey: (row: T) => string
  loading: boolean
  emptyTitle: string
  emptyMessage?: string
}) {
  if (loading) {
    return (
      <div className="space-y-2" aria-busy="true">
        {Array.from({ length: 3 }).map((_, i) => (
          <div key={i} className="space-y-2 rounded-xl border border-border-soft bg-surface p-4 shadow-card">
            <Skeleton className="h-4 w-2/3" />
            <Skeleton className="h-3 w-1/2" />
            <Skeleton className="h-3 w-3/4" />
          </div>
        ))}
      </div>
    )
  }
  if (rows.length === 0) {
    return (
      <div className="rounded-xl border border-border-soft bg-surface px-4 py-2 shadow-card">
        <EmptyState title={emptyTitle} message={emptyMessage} />
      </div>
    )
  }
  const headingIndex = columns.findIndex((c) => c.header.trim() !== '')
  const rest = columns.slice(headingIndex + 1)
  return (
    <ul className="space-y-2" data-record-cards>
      {rows.map((row) => (
        <li key={rowKey(row)} className="min-w-0 rounded-xl border border-border-soft bg-surface p-4 text-sm shadow-card">
          <div className="flex min-w-0 items-start gap-3">
            {columns.slice(0, Math.max(headingIndex, 0)).map((c) => (
              <div key={c.key} className="shrink-0">
                {c.render(row)}
              </div>
            ))}
            {headingIndex >= 0 ? (
              <div className="min-w-0 flex-1 break-words font-medium text-text">
                <span className="sr-only">{columns[headingIndex].header}: </span>
                {columns[headingIndex].render(row)}
              </div>
            ) : null}
          </div>
          <dl className="mt-2 grid grid-cols-[minmax(0,auto)_minmax(0,1fr)] gap-x-3 gap-y-1.5">
            {rest.filter((c) => c.header.trim()).map((c) => (
              <div key={c.key} className="col-span-2 grid grid-cols-subgrid items-baseline">
                <dt className="text-xs font-medium uppercase tracking-wide text-text-muted">{c.header}</dt>
                <dd className="min-w-0 break-words text-text">{c.render(row)}</dd>
              </div>
            ))}
          </dl>
          {/* Unlabelled columns after the heading are actions: kept together under the details. */}
          {rest.some((c) => !c.header.trim()) ? (
            <div className="mt-3 flex flex-wrap items-center gap-2">
              {rest.filter((c) => !c.header.trim()).map((c) => (
                <div key={c.key} className="min-w-0">
                  {c.render(row)}
                </div>
              ))}
            </div>
          ) : null}
        </li>
      ))}
    </ul>
  )
}

export function Pagination({
  page,
  pageSize,
  total,
  onPageChange,
}: {
  page: number
  pageSize: number
  total: number
  onPageChange: (page: number) => void
}) {
  const totalPages = Math.max(1, Math.ceil(total / pageSize))
  if (totalPages <= 1) return null
  const from = total === 0 ? 0 : (page - 1) * pageSize + 1
  const to = Math.min(page * pageSize, total)
  return (
    <div className="mt-3 flex flex-wrap items-center justify-between gap-3 text-sm text-text-muted">
      <span>
        {from}-{to} of {total}
      </span>
      <div className="flex items-center gap-1">
        <button
          type="button"
          aria-label="Previous page"
          disabled={page <= 1}
          onClick={() => onPageChange(page - 1)}
          className="flex h-10 w-10 pointer-coarse:h-11 pointer-coarse:w-11 items-center justify-center rounded-lg border border-border bg-surface hover:bg-page-bg disabled:opacity-40 disabled:hover:bg-surface"
        >
          <ChevronLeftIcon className="h-4 w-4" />
        </button>
        <span className="px-2">
          Page {page} of {totalPages}
        </span>
        <button
          type="button"
          aria-label="Next page"
          disabled={page >= totalPages}
          onClick={() => onPageChange(page + 1)}
          className="flex h-10 w-10 pointer-coarse:h-11 pointer-coarse:w-11 items-center justify-center rounded-lg border border-border bg-surface hover:bg-page-bg disabled:opacity-40 disabled:hover:bg-surface"
        >
          <ChevronRightIcon className="h-4 w-4" />
        </button>
      </div>
    </div>
  )
}
