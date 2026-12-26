import { useEffect, useRef } from 'react'

export interface TabItem {
  id: string
  label: string
  count?: number
}

/** Underlined tab bar — active tab uses the brand colour (navy) text over an indigo underline. */
export function Tabs({
  tabs,
  active,
  onChange,
  className = '',
}: {
  tabs: TabItem[]
  active: string
  onChange: (id: string) => void
  className?: string
}) {
  // On a phone the bar scrolls sideways: keep the selected tab in view (also after a reload on a later tab), without
  // moving the page itself.
  const listRef = useRef<HTMLDivElement>(null)
  useEffect(() => {
    const list = listRef.current
    const tab = list?.querySelector<HTMLElement>('[aria-selected="true"]')
    if (!list || !tab || list.scrollWidth <= list.clientWidth) return
    const left = tab.getBoundingClientRect().left - list.getBoundingClientRect().left + list.scrollLeft
    if (left < list.scrollLeft || left + tab.offsetWidth > list.scrollLeft + list.clientWidth) {
      list.scrollLeft = Math.max(0, left - 16)
    }
  }, [active])

  return (
    <div ref={listRef} role="tablist" className={`flex gap-6 overflow-x-auto overscroll-x-contain border-b border-border-soft ${className}`}>
      {tabs.map((t) => {
        const isActive = t.id === active
        return (
          <button
            key={t.id}
            type="button"
            role="tab"
            aria-selected={isActive}
            onClick={() => onChange(t.id)}
            className={`-mb-px flex-shrink-0 whitespace-nowrap border-b-2 px-0.5 py-3 text-sm font-medium transition-colors pointer-coarse:min-h-11 ${
              isActive ? 'border-button text-brand-ink' : 'border-transparent text-text-muted hover:border-border hover:text-text'
            }`}
          >
            {t.label}
            {t.count !== undefined ? (
              <span
                className={`ml-2 inline-flex min-w-5 items-center justify-center rounded-full px-1.5 py-px text-xs tabular-nums ${
                  isActive ? 'bg-indigo-soft text-button-ink' : 'bg-surface-muted text-text-muted'
                }`}
              >
                {t.count}
              </span>
            ) : null}
          </button>
        )
      })}
    </div>
  )
}
