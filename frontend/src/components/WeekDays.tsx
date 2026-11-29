import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { CalendarCheck, ChevronDown, Clock, Sigma, Wallet } from 'lucide-react'
import { fdate, money, num } from '@/lib/format'
import { Card, cn } from '@/components/ui'

interface Part { from: string; to: string; collected: string; khata_count: number; this_week: string; old_thakit: string; advance: string; penalty: string; old_khata: string }
export interface WeekDaysData {
  collection_day: Part & { date: string; khata_due: number; khata_paid: number; thakit_count: number; thakit_amount: string }
  rest: Part & { payers: { id: number; khata_no: string; name: string; date: string; amount: string; thakit: string }[] }
  week_total: string
  cash: null | { collected: string; loans_given: string; expenses: string; expense_count: number; available: string }
}

/** Small "what the money was for" chips – zeros are hidden. */
function Split({ p, lateLabel }: { p: Part; lateLabel?: boolean }) {
  const { t } = useTranslation()
  const items: [string, string, string][] = [
    [lateLabel ? t('weekly.days.lateThisWeek') : t('weekly.days.thisWeek'), p.this_week, lateLabel ? 'bg-orange-50 text-orange-700' : 'bg-green-50 text-green-700'],
    [t('weekly.days.oldThakit'), p.old_thakit, 'bg-red-50 text-red-700'],
    [t('weekly.days.advance'), p.advance, 'bg-violet-50 text-violet-700'],
    [t('weekly.days.penalty'), p.penalty, 'bg-amber-50 text-amber-800'],
    [t('weekly.days.oldKhata'), p.old_khata, 'bg-slate-100 text-slate-700'],
  ]
  const shown = items.filter(([, v]) => num(v) > 0)
  if (!shown.length) return null
  return (
    <div className="mt-2 flex flex-wrap gap-1.5 text-[11px] font-semibold">
      {shown.map(([k, v, c]) => <span key={k} className={cn('rounded-md px-1.5 py-0.5', c)}>{k} {money(v)}</span>)}
    </div>
  )
}

export default function WeekDays({ d, weekday }: { d: WeekDaysData; weekday: number }) {
  const { t } = useTranslation()
  const nav = useNavigate()
  const [open, setOpen] = useState(false)
  const days = t('weekdays', { returnObjects: true }) as unknown as string[]
  const cd = d.collection_day
  const rest = d.rest
  const cash = d.cash

  return (
    <div className="mt-3 grid gap-3 md:grid-cols-2">
      {/* 1 · collection day (Tuesday) */}
      <Card className="border-l-4 border-l-green-600 p-3">
        <div className="flex items-start justify-between gap-2">
          <div className="flex items-center gap-2">
            <CalendarCheck className="h-5 w-5 text-green-700" />
            <div>
              <div className="text-sm font-bold text-navy-900">{days[weekday]} · {t('weekly.days.collectionDay')}</div>
              <div className="text-[11px] text-slate-500">{fdate(cd.date)}</div>
            </div>
          </div>
          <div className="text-right text-xl font-extrabold tabular-nums text-ok">{money(cd.collected)}</div>
        </div>
        <Split p={cd} />
        <div className="mt-2 grid grid-cols-3 gap-2 border-t border-slate-100 pt-2 text-center text-[11px]">
          <div><div className="text-slate-500">{t('weekly.days.dueKhata')}</div><b className="text-sm">{cd.khata_due}</b></div>
          <div><div className="text-slate-500">{t('weekly.days.paidKhata')}</div><b className="text-sm text-ok">{cd.khata_paid}</b></div>
          <div><div className="text-slate-500">{t('weekly.days.thakitAfter')}</div><b className="text-sm text-over">{cd.thakit_count} · {money(cd.thakit_amount)}</b></div>
        </div>
      </Card>

      {/* 2 · the days after it (Wednesday → Monday): late payments */}
      <Card className="border-l-4 border-l-orange-500 p-3">
        <div className="flex items-start justify-between gap-2">
          <div className="flex items-center gap-2">
            <Clock className="h-5 w-5 text-orange-600" />
            <div>
              <div className="text-sm font-bold text-navy-900">{days[(weekday + 1) % 7]} → {days[(weekday + 6) % 7]} · {t('weekly.days.thakitRecovery')}</div>
              <div className="text-[11px] text-slate-500">{fdate(rest.from)} – {fdate(rest.to)} · {rest.khata_count} {t('weekly.khata')}</div>
            </div>
          </div>
          <div className="text-right text-xl font-extrabold tabular-nums text-pend">{money(rest.collected)}</div>
        </div>
        <Split p={rest} lateLabel />
        {rest.payers.length > 0 && (
          <>
            <button onClick={() => setOpen((o) => !o)} className="mt-2 flex w-full items-center justify-between border-t border-slate-100 pt-2 text-[11px] font-semibold text-navy-800">
              {t('weekly.days.whoPaid', { count: rest.payers.length })}
              <ChevronDown className={cn('h-4 w-4 transition', open && 'rotate-180')} />
            </button>
            {open && (
              <div className="mt-1 max-h-60 divide-y divide-slate-100 overflow-auto">
                {rest.payers.map((p) => (
                  <button key={p.id} onClick={() => nav(`/khata/${p.id}`)} className="flex w-full items-center justify-between gap-2 py-1.5 text-left text-xs">
                    <span className="min-w-0"><span className="block truncate font-semibold text-navy-900">{p.name}</span><span className="text-[10px] text-slate-500">{p.khata_no} · {fdate(p.date)}</span></span>
                    <span className="shrink-0 text-right"><b className="tabular-nums">{money(p.amount)}</b>{num(p.thakit) > 0 && <span className="block text-[10px] text-orange-700">{t('weekly.days.thakitPart')} {money(p.thakit)}</span>}</span>
                  </button>
                ))}
              </div>
            )}
          </>
        )}
      </Card>

      {/* 3 · Monday: one number for the whole week */}
      <Card className="flex items-center justify-between gap-3 bg-navy-800 p-3 text-white">
        <div className="flex items-center gap-2">
          <Sigma className="h-5 w-5 text-white/80" />
          <div>
            <div className="text-sm font-bold">{days[(weekday + 6) % 7]} · {t('weekly.days.weekTotal')}</div>
            <div className="text-[11px] text-white/70">{money(cd.collected)} + {money(rest.collected)}</div>
          </div>
        </div>
        <div className="text-2xl font-extrabold tabular-nums">{money(d.week_total)}</div>
      </Card>

      {/* 4 · cash in hand: collected − loans given − expenses */}
      {cash && (
        <Card className="p-3">
          <div className="mb-1 flex items-center gap-2 text-sm font-bold text-navy-900"><Wallet className="h-5 w-5 text-navy-800" />{t('weekly.days.available')}</div>
          <div className="divide-y divide-slate-100 text-sm">
            <div className="flex justify-between py-1"><span className="text-slate-600">+ {t('weekly.days.totalCollected')}</span><b className="tabular-nums text-ok">{money(cash.collected)}</b></div>
            <div className="flex justify-between py-1"><span className="text-slate-600">− {t('weekly.days.loansGiven')}</span><b className="tabular-nums text-over">{money(cash.loans_given)}</b></div>
            <div className="flex justify-between py-1"><span className="text-slate-600">− {t('weekly.days.expenses')}{cash.expense_count ? ` (${cash.expense_count})` : ''}</span><b className="tabular-nums text-over">{money(cash.expenses)}</b></div>
            <div className="flex justify-between py-1.5"><span className="font-bold text-navy-900">= {t('weekly.days.availableShort')}</span><b className={cn('text-lg tabular-nums', num(cash.available) < 0 ? 'text-over' : 'text-ok')}>{money(cash.available)}</b></div>
          </div>
          {num(cash.available) < 0 && <div className="mt-1 text-[11px] text-slate-500">{t('weekly.days.negativeHint')}</div>}
        </Card>
      )}
    </div>
  )
}
