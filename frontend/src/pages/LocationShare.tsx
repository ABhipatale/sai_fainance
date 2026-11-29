import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { useQuery } from '@tanstack/react-query'
import { CheckCircle2, MapPin, ShieldCheck, XCircle } from 'lucide-react'
import { get, post } from '@/lib/api'
import { getPosition } from '@/lib/geo'
import { LanguageSwitcher } from '@/components/Layout'
import { Button, Card, Skeleton, errMsg } from '@/components/ui'

/** Public page opened by the customer from the link – nothing is shared unless they press the button. */
export default function LocationShare() {
  const { token } = useParams()
  const { t } = useTranslation()
  const q = useQuery({ queryKey: ['public-location', token], queryFn: () => get<{ finance: string; first_name: string; status: string }>(`/public/location/${token}`), retry: false })
  const [done, setDone] = useState<'' | 'shared' | 'declined'>('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')

  const share = async () => {
    setBusy(true); setErr('')
    const p = await getPosition(15000)
    if (!p) { setBusy(false); setErr(t('location.public.gpsDenied')); return }
    try { await post(`/public/location/${token}`, { lat: p.lat, lng: p.lng, accuracy: Math.round(p.accuracy) }); setDone('shared') }
    catch (e) { setErr(errMsg(e, t)) }
    setBusy(false)
  }
  const decline = async () => {
    setBusy(true)
    try { await post(`/public/location/${token}`, { decline: true }); setDone('declined') } catch (e) { setErr(errMsg(e, t)) }
    setBusy(false)
  }

  const status = done || q.data?.status
  return (
    <div className="min-h-screen bg-gradient-to-b from-navy-800 to-navy-900 px-4 py-6">
      <div className="mx-auto max-w-md">
        <div className="mb-4 flex justify-end"><LanguageSwitcher /></div>
        <Card className="p-6 text-center">
          {q.isLoading && <Skeleton className="h-40 w-full" />}
          {q.isError && <p className="text-over">{t('location.public.invalid')}</p>}
          {q.data && (
            <>
              <div className="mx-auto mb-3 grid h-14 w-14 place-items-center rounded-full bg-navy-50 text-navy-800"><MapPin className="h-7 w-7" /></div>
              <h1 className="text-xl font-extrabold text-navy-900">{q.data.finance}</h1>
              {status === 'pending' && (
                <>
                  <p className="mt-3 text-slate-700">{t('location.public.ask', { name: q.data.first_name })}</p>
                  <p className="mt-2 flex items-start gap-2 rounded-xl bg-slate-50 p-3 text-left text-xs text-slate-600"><ShieldCheck className="mt-0.5 h-4 w-4 shrink-0 text-ok" />{t('location.public.privacy')}</p>
                  {err && <p className="mt-3 text-sm font-medium text-over">{err}</p>}
                  <div className="mt-5 space-y-2">
                    <Button full size="lg" loading={busy} onClick={share} icon={<MapPin className="h-5 w-5" />}>{t('location.public.share')}</Button>
                    <Button full variant="ghost" disabled={busy} onClick={decline}>{t('location.public.decline')}</Button>
                  </div>
                </>
              )}
              {status === 'shared' && <p className="mt-4 flex items-center justify-center gap-2 font-semibold text-ok"><CheckCircle2 className="h-5 w-5" />{t('location.public.thanks')}</p>}
              {status === 'declined' && <p className="mt-4 flex items-center justify-center gap-2 text-slate-600"><XCircle className="h-5 w-5" />{t('location.public.declined')}</p>}
              {status === 'expired' && <p className="mt-4 text-slate-600">{t('location.public.expired')}</p>}
            </>
          )}
        </Card>
      </div>
    </div>
  )
}
