import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Copy, MapPin, MessageCircle, Navigation } from 'lucide-react'
import { get, post } from '@/lib/api'
import { fdatetime, mapsUrl, waUrl } from '@/lib/format'
import { useAuth } from '@/lib/auth'
import { useToast } from '@/lib/toast'
import { Button, Card, cn, errMsg } from './ui'

const TONE: Record<string, string> = { pending: 'bg-amber-50 text-amber-800', shared: 'bg-green-50 text-green-700', declined: 'bg-red-50 text-red-700', expired: 'bg-slate-100 text-slate-500' }

/** Ask a customer (by WhatsApp link) to share their current location – only with their consent. */
export default function CustomerLocation({ customer }: { customer: { id: number; name: string; mobile?: string | null } }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const toast = useToast()
  const qc = useQueryClient()
  const [link, setLink] = useState<string | null>(null)
  const list = useQuery({ queryKey: ['location-requests', customer.id], queryFn: () => get<any[]>(`/customers/${customer.id}/location-requests`) })
  const create = useMutation({
    mutationFn: () => post<any>(`/customers/${customer.id}/location-requests`),
    onSuccess: (r) => { setLink(r.url); qc.invalidateQueries({ queryKey: ['location-requests', customer.id] }) },
    onError: (e) => toast.error(errMsg(e, t)),
  })
  const apply = useMutation({
    mutationFn: (id: number) => post(`/location-requests/${id}/apply`),
    onSuccess: () => { toast.success(t('location.cust.applied')); qc.invalidateQueries({ queryKey: ['customer'] }) },
    onError: (e) => toast.error(errMsg(e, t)),
  })
  const msg = link ? t('location.cust.message', { link }) : ''
  const rows = list.data ?? []

  return (
    <Card className="mb-4 p-4">
      <div className="flex items-center justify-between gap-2">
        <div className="flex items-center gap-2 font-bold text-navy-900"><Navigation className="h-5 w-5 text-navy-800" />{t('location.cust.title')}</div>
        {can('customers.update') && <Button size="sm" loading={create.isPending} icon={<MapPin className="h-4 w-4" />} onClick={() => create.mutate()}>{t('location.cust.ask')}</Button>}
      </div>
      <p className="mt-1 text-xs text-slate-500">{t('location.cust.hint')}</p>

      {link && (
        <div className="mt-3 rounded-xl bg-navy-50 p-3">
          <div className="break-all text-xs text-navy-900">{link}</div>
          <div className="mt-2 flex gap-2">
            {customer.mobile && <a href={waUrl(customer.mobile, msg)} target="_blank" rel="noreferrer" className="inline-flex h-9 flex-1 items-center justify-center gap-1.5 rounded-lg bg-ok text-sm font-semibold text-white"><MessageCircle className="h-4 w-4" />{t('location.cust.sendWa')}</a>}
            <Button size="sm" variant="secondary" icon={<Copy className="h-4 w-4" />} onClick={() => { navigator.clipboard?.writeText(msg); toast.success(t('location.cust.copied')) }}>{t('location.cust.copy')}</Button>
          </div>
        </div>
      )}

      {rows.length > 0 && (
        <div className="mt-3 divide-y divide-slate-100">
          {rows.map((r) => (
            <div key={r.id} className="flex items-center gap-2 py-2 text-xs">
              <span className={cn('rounded-full px-2 py-0.5 font-bold', TONE[r.status])}>{t(`location.status.${r.status}`)}</span>
              <span className="min-w-0 flex-1 truncate text-slate-500">{fdatetime(r.responded_at ?? r.created_at)}{r.requested_by ? ` · ${r.requested_by}` : ''}{r.accuracy ? ` · ±${r.accuracy}m` : ''}</span>
              {r.status === 'shared' && (
                <>
                  <a href={mapsUrl(r.lat, r.lng)} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 rounded-lg bg-orange-50 px-2 py-1 font-semibold text-pend"><MapPin className="h-3.5 w-3.5" />{t('openMap')}</a>
                  {can('customers.update') && <button onClick={() => apply.mutate(r.id)} className="rounded-lg bg-slate-100 px-2 py-1 font-semibold text-navy-800">{t('location.cust.save')}</button>}
                </>
              )}
            </div>
          ))}
        </div>
      )}
    </Card>
  )
}
