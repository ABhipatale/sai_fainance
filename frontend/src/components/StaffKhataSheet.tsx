import { useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { useQuery } from '@tanstack/react-query'
import { getPage } from '@/lib/api'
import { fdate, money, num } from '@/lib/format'
import { EmptyState, ListSkeleton, Segmented, Sheet, cn } from '@/components/ui'
import { TONE_STYLE, type LoanCard } from '@/components/FlowParts'

type Tab = 'all' | 'thakit'

/** Every khata of one recovery person: all of them by weeks left, or only the overdue ones (old + current). */
export default function StaffKhataSheet({ user, onClose }: { user: { id: number; name: string } | null; onClose: () => void }) {
  const { t } = useTranslation()
  const nav = useNavigate()
  const [tab, setTab] = useState<Tab>('thakit')
  const q = useQuery({
    queryKey: ['sheet', 'staff', user?.id],
    queryFn: () => getPage<LoanCard>('/khata-sheet', { recovery_user_id: user!.id }),
    enabled: !!user,
  })
  const all = useMemo(() => q.data?.data ?? [], [q.data])
  // overdue = behind on at least one week, however old – the longest-overdue first
  const thakit = useMemo(() => all.filter((c) => c.pending_weeks > 0).sort((a, b) => b.pending_weeks - a.pending_weeks || num(b.net_due_now) - num(a.net_due_now)), [all])
  const rows = tab === 'thakit' ? thakit : all
  const thakitTotal = thakit.reduce((s, c) => s + num(c.net_due_now), 0)
  const outstanding = all.reduce((s, c) => s + num(c.total_outstanding), 0)

  return (
    <Sheet open={!!user} onClose={onClose} wide title={`${t('staffKhata.title')} · ${user?.name ?? ''}`}>
      <div className="mb-3 grid grid-cols-3 divide-x divide-slate-100 rounded-xl bg-slate-50 py-2 text-center">
        <div><div className="text-[10px] uppercase text-slate-500">{t('staffKhata.khata')}</div><div className="font-extrabold text-navy-900">{all.length}</div></div>
        <div><div className="text-[10px] uppercase text-slate-500">{t('staffKhata.thakitKhata')}</div><div className="font-extrabold text-over">{thakit.length} · {money(thakitTotal)}</div></div>
        <div><div className="text-[10px] uppercase text-slate-500">{t('staffKhata.outstanding')}</div><div className="font-extrabold text-navy-900">{money(outstanding)}</div></div>
      </div>
      <Segmented className="mb-3" value={tab} onChange={setTab} options={[
        { value: 'thakit', label: `${t('staffKhata.thakitKhata')} (${thakit.length})` },
        { value: 'all', label: `${t('staffKhata.all')} (${all.length})` },
      ]} />

      {q.isLoading && <ListSkeleton rows={5} h="h-12" />}
      {q.data && rows.length === 0 && <EmptyState title={tab === 'thakit' ? t('staffKhata.noThakit') : t('staffKhata.empty')} />}

      <div className="divide-y divide-slate-100">
        {rows.map((c, i) => {
          const st = TONE_STYLE[c.tone] ?? TONE_STYLE.green
          const head = tab === 'all' && (i === 0 || rows[i - 1].weeks_left !== c.weeks_left)
          return (
            <div key={c.id}>
              {head && <div className="bg-slate-100/80 px-2 text-[10px] font-bold uppercase leading-[18px] tracking-wide text-navy-800">{c.weeks_left === 0 ? t('sheet.groupDone') : t('sheet.groupLeft', { count: c.weeks_left })}</div>}
              <button onClick={() => { onClose(); nav(`/khata/${c.id}`) }} className={cn('flex w-full items-center gap-2 border-l-4 py-2 pl-2 pr-1 text-left', st.bar, st.row)}>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-semibold text-navy-900">{c.customer?.name}</span>
                  <span className="block truncate text-[11px] text-slate-500">{c.khata_no}{c.customer?.village ? ` · ${c.customer.village}` : ''} · {c.paid_installments}/{c.installments_count} · {t('sheet.weekly')} {money(c.weekly_amount)}</span>
                </span>
                {c.pending_weeks > 0 ? (
                  <span className="shrink-0 text-right">
                    <span className={cn('inline-block rounded-full px-2 py-0.5 text-xs font-bold ring-1 ring-inset', TONE_STYLE.thakit.chip)}>{t('staffKhata.weeksThakit', { count: c.pending_weeks })} · {money(c.net_due_now)}</span>
                    {c.next_due_date && <span className="block text-[10px] text-slate-500">{t('staffKhata.since')} {fdate(c.next_due_date)}</span>}
                  </span>
                ) : (
                  <span className="shrink-0 text-xs font-semibold text-ok">{t('staffKhata.onTime')}</span>
                )}
              </button>
            </div>
          )
        })}
      </div>
    </Sheet>
  )
}
