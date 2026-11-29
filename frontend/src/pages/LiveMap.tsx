import { useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useQuery } from '@tanstack/react-query'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import { RefreshCw } from 'lucide-react'
import { get } from '@/lib/api'
import { fdatetime, money, todayISO } from '@/lib/format'
import { Card, EmptyState, ErrorState, Input, ListSkeleton, PageHeader, cn } from '@/components/ui'

interface Staff {
  id: number; name: string; area: string | null; on_duty: boolean; duty_started_at: string | null
  last: { lat: number; lng: number; accuracy: number | null; at: string } | null; today_count: number; today_amount: string
}
interface Trail {
  points: { lat: number; lng: number; at: string }[]
  sessions: { started_at: string; ended_at: string | null }[]
  payments: { id: number; receipt_no: string; amount: string; customer: string; khata_no: string; lat: number | null; lng: number | null; at: string }[]
}

const DEFAULT: [number, number] = [18.5204, 73.8567]
const minutesAgo = (at: string) => Math.round((Date.now() - new Date(at.replace(' ', 'T')).getTime()) / 60000)

/** A coloured dot marker (no image files needed). */
const dot = (color: string, label = '') => L.divIcon({
  className: '',
  html: `<div style="background:${color};color:#fff;border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.4);border-radius:9999px;min-width:22px;height:22px;padding:0 5px;display:flex;align-items:center;justify-content:center;font:700 11px system-ui">${label}</div>`,
  iconSize: [22, 22], iconAnchor: [11, 11],
})
const esc = (s: string) => s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]!))

export default function LiveMap() {
  const { t } = useTranslation()
  const el = useRef<HTMLDivElement>(null)
  const map = useRef<L.Map | null>(null)
  const layer = useRef<L.LayerGroup | null>(null)
  const [sel, setSel] = useState<number | null>(null)
  const [date, setDate] = useState(todayISO())

  const live = useQuery({ queryKey: ['staff-live'], queryFn: () => get<Staff[]>('/staff-locations/live'), refetchInterval: 30_000 })
  const trail = useQuery({ queryKey: ['staff-trail', sel, date], queryFn: () => get<Trail>(`/staff-locations/${sel}/trail`, { date }), enabled: !!sel, refetchInterval: date === todayISO() ? 60_000 : false })

  useEffect(() => {
    if (!el.current || map.current) return
    map.current = L.map(el.current).setView(DEFAULT, 10)
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(map.current)
    layer.current = L.layerGroup().addTo(map.current)
    return () => { map.current?.remove(); map.current = null }
  }, [])

  // draw: everyone's last position, or one person's route + payment spots
  useEffect(() => {
    const m = map.current, g = layer.current
    if (!m || !g) return
    g.clearLayers()
    const bounds: L.LatLngExpression[] = []
    if (sel && trail.data) {
      const pts = trail.data.points.map((p) => [p.lat, p.lng] as [number, number])
      if (pts.length) {
        L.polyline(pts, { color: '#1e3a8a', weight: 4, opacity: 0.7 }).addTo(g)
        L.marker(pts[0], { icon: dot('#64748b', 'S') }).bindTooltip(`${t('location.live.start')} ${fdatetime(trail.data.points[0].at)}`).addTo(g)
        L.marker(pts[pts.length - 1], { icon: dot('#16a34a', '●') }).bindTooltip(`${t('location.live.lastSeen')} ${fdatetime(trail.data.points[pts.length - 1].at)}`).addTo(g)
        bounds.push(...pts)
      }
      trail.data.payments.filter((p) => p.lat !== null && p.lng !== null).forEach((p) => {
        L.marker([p.lat!, p.lng!], { icon: dot('#ea580c', '₹') })
          .bindPopup(`<b>${esc(p.customer ?? '')}</b><br>${esc(p.khata_no ?? '')} · ${esc(money(p.amount))}<br>${esc(fdatetime(p.at))}`).addTo(g)
        bounds.push([p.lat!, p.lng!])
      })
    } else {
      (live.data ?? []).filter((s) => s.last).forEach((s) => {
        L.marker([s.last!.lat, s.last!.lng], { icon: dot(s.on_duty ? '#16a34a' : '#94a3b8', s.name.slice(0, 1).toUpperCase()) })
          .bindPopup(`<b>${esc(s.name)}</b><br>${esc(fdatetime(s.last!.at))}<br>${s.today_count} · ${esc(money(s.today_amount))}`)
          .on('click', () => setSel(s.id)).addTo(g)
        bounds.push([s.last!.lat, s.last!.lng])
      })
    }
    if (bounds.length) m.fitBounds(L.latLngBounds(bounds), { padding: [30, 30], maxZoom: 16 })
  }, [live.data, trail.data, sel, t])

  const staff = live.data ?? []
  const selected = staff.find((s) => s.id === sel)

  return (
    <div>
      <PageHeader title={t('nav.live')} subtitle={t('location.live.subtitle')} />
      <div className="grid gap-3 lg:grid-cols-[320px_1fr]">
        <div className="space-y-2 lg:max-h-[70vh] lg:overflow-auto">
          {sel && (
            <Card className="space-y-2 p-3">
              <div className="flex items-center justify-between"><b className="text-navy-900">{selected?.name}</b><button onClick={() => setSel(null)} className="text-xs font-semibold text-navy-800 underline">{t('location.live.everyone')}</button></div>
              <Input type="date" value={date} max={todayISO()} onChange={(e) => setDate(e.target.value || todayISO())} />
              {trail.data && (
                <div className="text-xs text-slate-600">
                  {trail.data.sessions.map((s, i) => <div key={i}>{t('location.live.duty')} {fdatetime(s.started_at)} → {s.ended_at ? fdatetime(s.ended_at) : t('location.live.now')}</div>)}
                  <div className="mt-1">{t('location.live.points', { count: trail.data.points.length })} · {t('location.live.payments', { count: trail.data.payments.length })}</div>
                  {trail.data.payments.some((p) => p.lat === null) && <div className="text-slate-400">{t('location.live.noGpsPayments')}</div>}
                </div>
              )}
            </Card>
          )}
          {live.isLoading && <ListSkeleton rows={4} h="h-14" />}
          {live.isError && <ErrorState error={live.error} onRetry={() => live.refetch()} />}
          {live.data && staff.length === 0 && <EmptyState title={t('location.live.noStaff')} />}
          {staff.map((s) => {
            const ago = s.last ? minutesAgo(s.last.at) : null
            return (
              <button key={s.id} onClick={() => setSel(s.id)} className={cn('flex w-full items-center gap-3 rounded-xl bg-white p-3 text-left ring-1 ring-slate-200', sel === s.id && 'ring-2 ring-navy-800')}>
                <span className={cn('h-3 w-3 shrink-0 rounded-full', s.on_duty ? 'bg-green-500' : 'bg-slate-300')} />
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-semibold text-navy-900">{s.name}</span>
                  <span className="block truncate text-[11px] text-slate-500">
                    {s.on_duty ? t('location.live.onDuty') : t('location.live.offDuty')}
                    {ago !== null ? ` · ${ago < 1 ? t('location.live.justNow') : t('location.live.minAgo', { count: ago })}` : ` · ${t('location.live.never')}`}
                  </span>
                </span>
                <span className="shrink-0 text-right text-[11px] text-slate-600"><b className="block text-sm text-ok">{money(s.today_amount)}</b>{s.today_count} {t('location.live.today')}</span>
              </button>
            )
          })}
          <button onClick={() => { live.refetch(); trail.refetch() }} className="flex items-center gap-1 text-xs font-semibold text-navy-800"><RefreshCw className="h-3.5 w-3.5" />{t('location.live.refresh')}</button>
        </div>
        <Card className="overflow-hidden"><div ref={el} className="h-[60vh] w-full lg:h-[70vh]" /></Card>
      </div>
      <p className="mt-2 text-[11px] text-slate-500">{t('location.live.note')}</p>
    </div>
  )
}
