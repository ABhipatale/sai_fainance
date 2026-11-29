<?php

namespace App\Http\Controllers\Api;

use App\Models\DutySession;
use App\Models\Payment;
use App\Models\StaffLocation;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use App\Support\Scope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recovery staff duty tracking. Location is recorded ONLY between "start duty" and "end duty",
 * which the staff member presses themselves – never outside working time.
 */
class DutyController extends ApiController
{
    public const MIN_SECONDS = 25;    // ignore pings closer together than this
    public const KEEP_DAYS = 90;      // older points are deleted every night

    private function open(int $userId): ?DutySession
    {
        return DutySession::where('user_id', $userId)->whereNull('ended_at')->latest('id')->first();
    }

    private function point(Request $r, DutySession $s): void
    {
        $d = $r->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0|max:100000',
        ]);
        StaffLocation::create([
            'user_id' => $s->user_id, 'duty_session_id' => $s->id, 'lat' => $d['lat'], 'lng' => $d['lng'],
            'accuracy' => isset($d['accuracy']) ? (int) round($d['accuracy']) : null, 'recorded_at' => now(),
        ]);
    }

    public function me(Request $r)
    {
        $s = $this->open($this->user($r)->id);
        return $this->ok(['on_duty' => (bool) $s, 'started_at' => $s?->started_at?->toDateTimeString()]);
    }

    public function start(Request $r)
    {
        $u = $this->user($r);
        $s = $this->open($u->id) ?? DutySession::create(['user_id' => $u->id, 'started_at' => now()]);
        if ($r->filled('lat')) {
            $this->point($r, $s);
        }
        Audit::log('duty.started', $u);
        return $this->ok(['on_duty' => true, 'started_at' => $s->started_at->toDateTimeString()], 'Duty started');
    }

    public function stop(Request $r)
    {
        $u = $this->user($r);
        if ($s = $this->open($u->id)) {
            if ($r->filled('lat')) {
                $this->point($r, $s);
            }
            $s->update(['ended_at' => now()]);
            Audit::log('duty.ended', $u);
        }
        return $this->ok(['on_duty' => false], 'Duty ended');
    }

    public function ping(Request $r)
    {
        $s = $this->open($this->user($r)->id);
        if (!$s) {
            throw ValidationException::withMessages(['duty' => ['Duty is not started.']]);
        }
        $last = StaffLocation::where('duty_session_id', $s->id)->latest('id')->value('recorded_at');
        if ($last && Carbon::parse($last)->diffInSeconds(now()) < self::MIN_SECONDS) {
            return $this->ok(['saved' => false]);
        }
        $this->point($r, $s);
        return $this->ok(['saved' => true]);
    }

    /** Admin / manager: every recovery person – on duty or not, last known position, today's collection. */
    public function live(Request $r)
    {
        $u = $this->user($r);
        $staff = Scope::staff(User::query(), $u)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'mobile', 'assigned_area']);
        $ids = $staff->pluck('id');
        $lastIds = StaffLocation::whereIn('user_id', $ids)->groupBy('user_id')->selectRaw('max(id) as id')->pluck('id');
        $last = StaffLocation::whereIn('id', $lastIds)->get()->keyBy('user_id');
        $open = DutySession::whereIn('user_id', $ids)->whereNull('ended_at')->get()->keyBy('user_id');
        $today = now()->toDateString();
        $paid = Payment::where('status', 'completed')->where('payment_date', $today)->whereIn('collected_by', $ids)
            ->selectRaw('collected_by, count(*) c, sum(amount) s')->groupBy('collected_by')->get()->keyBy('collected_by');

        return $this->ok($staff->map(fn ($s) => [
            'id' => $s->id, 'name' => $s->name, 'area' => $s->assigned_area,
            'on_duty' => isset($open[$s->id]), 'duty_started_at' => $open[$s->id]->started_at ?? null,
            'last' => isset($last[$s->id]) ? ['lat' => $last[$s->id]->lat, 'lng' => $last[$s->id]->lng, 'accuracy' => $last[$s->id]->accuracy, 'at' => $last[$s->id]->recorded_at->toDateTimeString()] : null,
            'today_count' => (int) ($paid[$s->id]->c ?? 0),
            'today_amount' => Money::s(Money::p($paid[$s->id]->s ?? 0)),
        ])->values());
    }

    /** One person's route for a day + the places where payments were taken. */
    public function trail(Request $r, User $user)
    {
        $by = $this->user($r);
        abort_unless(Scope::staff(User::query(), $by)->whereKey($user->id)->exists(), 403);
        $d = $r->validate(['date' => 'nullable|date_format:Y-m-d']);
        $date = $d['date'] ?? now()->toDateString();

        $points = StaffLocation::where('user_id', $user->id)->whereBetween('recorded_at', [$date . ' 00:00:00', $date . ' 23:59:59'])
            ->orderBy('id')->get(['lat', 'lng', 'accuracy', 'recorded_at']);
        $sessions = DutySession::where('user_id', $user->id)->whereDate('started_at', $date)->orderBy('id')->get(['started_at', 'ended_at']);
        $payments = Payment::with(['customer:id,name', 'loan:id,khata_no'])->where('collected_by', $user->id)->where('payment_date', $date)
            ->where('status', 'completed')->orderBy('id')->get();

        return $this->ok([
            'user' => ['id' => $user->id, 'name' => $user->name],
            'date' => $date,
            'points' => $points->map(fn ($p) => ['lat' => $p->lat, 'lng' => $p->lng, 'at' => $p->recorded_at->toDateTimeString()]),
            'sessions' => $sessions->map(fn ($s) => ['started_at' => $s->started_at->toDateTimeString(), 'ended_at' => $s->ended_at?->toDateTimeString()]),
            'payments' => $payments->map(fn ($p) => [
                'id' => $p->id, 'receipt_no' => $p->receipt_no, 'amount' => $p->amount, 'customer' => $p->customer?->name,
                'khata_no' => $p->loan?->khata_no, 'lat' => $p->lat !== null ? (float) $p->lat : null, 'lng' => $p->lng !== null ? (float) $p->lng : null,
                'at' => $p->created_at?->toDateTimeString(),
            ]),
        ]);
    }
}
