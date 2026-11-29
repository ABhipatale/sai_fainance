import { useEffect, useRef } from 'react'
import { useTranslation } from 'react-i18next'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { MapPin, Power } from 'lucide-react'
import { get, post } from '@/lib/api'
import { fdatetime } from '@/lib/format'
import { freshPosition, getPosition, remember } from '@/lib/geo'
import { useToast } from '@/lib/toast'
import { cn, errMsg } from './ui'

const PING_MS = 60_000

/**
 * Recovery staff duty switch. Location is shared ONLY while duty is on, and only while the app is open
 * (a web app cannot track a phone in the background). The staff member always sees that it is on.
 */
export default function DutyBar() {
  const { t } = useTranslation()
  const toast = useToast()
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ['duty'], queryFn: () => get<{ on_duty: boolean; started_at: string | null }>('/duty'), refetchOnWindowFocus: true })
  const on = !!q.data?.on_duty
  const watch = useRef<number | null>(null)

  useEffect(() => {
    if (!on || !('geolocation' in navigator)) return
    watch.current = navigator.geolocation.watchPosition((p) => remember(p), () => {}, { enableHighAccuracy: true, maximumAge: 30_000 })
    const send = () => {
      const p = freshPosition(2 * 60_000)
      if (p) post('/duty/ping', { lat: p.lat, lng: p.lng, accuracy: Math.round(p.accuracy) }).catch(() => {})
    }
    const timer = window.setInterval(send, PING_MS)
    return () => {
      window.clearInterval(timer)
      if (watch.current !== null) navigator.geolocation.clearWatch(watch.current)
    }
  }, [on])

  const toggle = useMutation({
    mutationFn: async () => {
      const p = await getPosition()
      if (!on && !p) throw new Error(t('location.duty.needGps'))
      const body = p ? { lat: p.lat, lng: p.lng, accuracy: Math.round(p.accuracy) } : {}
      return post(on ? '/duty/stop' : '/duty/start', body)
    },
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['duty'] }); toast.success(on ? t('location.duty.ended') : t('location.duty.started')) },
    onError: (e) => toast.error(e instanceof Error && !('status' in e) ? e.message : errMsg(e, t)),
  })

  if (!q.data) return null
  return (
    <div className={cn('no-print flex items-center gap-2 px-4 py-1.5 text-xs md:px-8', on ? 'bg-green-700 text-white' : 'bg-slate-200 text-slate-700')}>
      {on ? <span className="relative flex h-2.5 w-2.5"><span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-white/70" /><span className="relative inline-flex h-2.5 w-2.5 rounded-full bg-white" /></span> : <MapPin className="h-3.5 w-3.5" />}
      <span className="min-w-0 flex-1 truncate">
        {on ? `${t('location.duty.on')} · ${fdatetime(q.data.started_at)} ${t('location.duty.since')} · ${t('location.duty.sharing')}` : t('location.duty.off')}
      </span>
      <button onClick={() => toggle.mutate()} disabled={toggle.isPending}
        className={cn('inline-flex shrink-0 items-center gap-1 rounded-full px-3 py-1 font-bold', on ? 'bg-white text-green-800' : 'bg-green-700 text-white')}>
        <Power className="h-3.5 w-3.5" />{toggle.isPending ? '…' : on ? t('location.duty.stop') : t('location.duty.start')}
      </button>
    </div>
  )
}
