<?php

namespace App\Http\Controllers\Api;

use App\Models\Expense;
use App\Models\FinanceSetting;
use App\Models\LoanAccount;
use App\Models\LoanInstallment;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Services\LoanMetrics;
use App\Support\Money;
use App\Support\Present;
use App\Support\Scope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Two "at a glance" screens for the owner:
 *  - sheet():  compact khata list (new khata at the bottom) with an optional Excel-like grid of every weekly installment
 *  - weekly(): everything that happened in one collection week (collection day → the day before the next one)
 */
class SheetController extends ApiController
{
    /** Compact, colour-coded list of all khata. Active by default; `status=closed` shows finished ones. */
    public function sheet(Request $r)
    {
        $u = $this->user($r);
        $status = $r->query('status') === 'closed' ? 'closed' : 'active';

        $loans = Scope::loans(LoanMetrics::query(), $u)->where('loan_accounts.status', $status)
            ->with(['customer.address', 'customer.assignment.recovery'])->get();

        $items = $loans->map(fn ($l) => Present::loan($l))->values();

        if ($r->filled('recovery_user_id')) {
            // 0 = khata whose customer has no recovery person yet
            $v = (int) $r->query('recovery_user_id');
            $items = $items->filter(fn ($c) => (int) ($c['customer']['recovery_user_id'] ?? 0) === $v);
        }
        if ($v = trim((string) $r->query('village'))) {
            $items = $items->filter(fn ($c) => mb_strtolower($c['customer']['village'] ?? '') === mb_strtolower($v));
        }
        if ($s = mb_strtolower(trim((string) $r->query('q')))) {
            $items = $items->filter(fn ($c) => str_contains(mb_strtolower(($c['customer']['name'] ?? '') . ' ' . ($c['customer']['mobile'] ?? '') . ' ' . $c['khata_no']), $s));
        }

        // "collection day" view: only khata with an installment on the next collection day (today if it is that day)
        $day = null;
        if ($r->boolean('collection_day')) {
            $wd = (int) FinanceSetting::get('collection_weekday', 2);
            $date = now()->startOfDay();
            while ($date->dayOfWeek !== $wd) {
                $date->addDay();
            }
            $day = $date->toDateString();
            $inst = LoanInstallment::whereIn('loan_account_id', $items->pluck('id'))->where('due_date', $day)->get()->keyBy('loan_account_id');
            $items = $items->filter(fn ($c) => isset($inst[$c['id']]))->map(function ($c) use ($inst) {
                $i = $inst[$c['id']];
                $c['day'] = ['number' => $i->number, 'amount' => $i->expected_amount, 'left' => Money::s($i->remainingPaise()), 'paid' => $i->remainingPaise() === 0];
                return $c;
            })->values();
        }

        // counts per colour are taken before the colour filter so the legend always shows every bucket
        $counts = $items->groupBy('tone')->map->count();
        if ($tone = $r->query('tone')) {
            $items = $items->filter(fn ($c) => $c['tone'] === $tone);
        }

        // oldest khata first … brand-new khata at the bottom; "fewest weeks left on top" is the default order
        $by = $r->query('sort', 'remaining');
        $dir = strtolower($r->query('dir', 'asc')) === 'desc' ? -1 : 1;
        $key = fn ($c) => match ($by) {
            'pending' => $c['pending_weeks'],
            'name' => mb_strtolower($c['customer']['name'] ?? ''),
            'village' => mb_strtolower($c['customer']['village'] ?? ''),
            'recent' => (string) $c['disbursement_date'],
            default => $c['weeks_left'],
        };
        $items = $items->sort(function ($a, $b) use ($key, $dir) {
            return (($key($a) <=> $key($b)) * $dir)
                ?: (strcmp((string) $a['disbursement_date'], (string) $b['disbursement_date']) ?: $a['id'] <=> $b['id']);
        })->values();

        $maxWeeks = (int) ($items->max('installments_count') ?? 0);
        if ($r->boolean('grid') && $items->isNotEmpty()) {
            $today = now()->toDateString();
            $cells = LoanInstallment::whereIn('loan_account_id', $items->pluck('id'))->orderBy('number')->get()->groupBy('loan_account_id');
            $items = $items->map(function ($c) use ($cells, $today) {
                $c['weeks'] = ($cells[$c['id']] ?? collect())->map(fn ($i) => [
                    'n' => $i->number, 'due' => $i->due_date->toDateString(), 'status' => $i->displayStatus($today),
                    'expected' => $i->expected_amount, 'paid' => $i->paid_amount,
                ])->values();
                return $c;
            });
        }

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => [
                'total' => $items->count(), 'max_weeks' => $maxWeeks, 'status' => $status,
                'tones' => array_merge(['thakit' => 0, 'extra' => 0, 'advance' => 0, 'green' => 0, 'done' => 0], $counts->all()),
                'pending_total' => Money::s($items->sum(fn ($c) => Money::p($c['net_due_now']))),
                'weekly_total' => Money::s($items->sum(fn ($c) => Money::p($c['weekly_amount']))),
                'collection_date' => $day,
                'day_total' => $day ? Money::s($items->sum(fn ($c) => Money::p($c['day']['amount']))) : null,
                'day_left' => $day ? Money::s($items->sum(fn ($c) => Money::p($c['day']['left']))) : null,
                'day_paid_count' => $day ? $items->filter(fn ($c) => $c['day']['paid'])->count() : null,
            ],
        ]);
    }

    /** Collection weekday ≤ $d – the start of the week that contains $d. */
    private function weekStart(Carbon $d, int $day): Carbon
    {
        $d = $d->copy()->startOfDay();
        return $d->subDays(($d->dayOfWeek - $day + 7) % 7);
    }

    /**
     * What the cash received between $from and $to paid for. "this_week" = installments falling due in the week,
     * "old_thakit" = installments from earlier weeks, "advance" = money ahead of the schedule.
     */
    private function breakdown(string $from, string $to, $customerIds, string $ws, string $we): array
    {
        $b = PaymentAllocation::query()
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->leftJoin('loan_installments', 'loan_installments.id', '=', 'payment_allocations.loan_installment_id')
            ->where('payments.status', 'completed')->whereBetween('payments.payment_date', [$from, $to])
            ->whereIn('payments.customer_id', $customerIds)
            ->selectRaw("coalesce(sum(case when payment_allocations.type = 'installment' and loan_installments.due_date between ? and ? then payment_allocations.amount else 0 end),0) as this_week", [$ws, $we])
            ->selectRaw("coalesce(sum(case when payment_allocations.type = 'installment' and loan_installments.due_date < ? then payment_allocations.amount else 0 end),0) as old_thakit", [$ws])
            ->selectRaw("coalesce(sum(case when payment_allocations.type = 'advance_deposit' or (payment_allocations.type = 'installment' and loan_installments.due_date > ?) then payment_allocations.amount else 0 end),0) as advance", [$we])
            ->selectRaw("coalesce(sum(case when payment_allocations.type = 'penalty' then payment_allocations.amount else 0 end),0) as penalty")
            ->selectRaw("coalesce(sum(case when payment_allocations.type = 'old_khata' then payment_allocations.amount else 0 end),0) as old_khata")
            ->first();
        $total = Money::p(Payment::where('status', 'completed')->whereBetween('payment_date', [$from, $to])->whereIn('customer_id', $customerIds)->sum('amount'));
        $count = Payment::where('status', 'completed')->whereBetween('payment_date', [$from, $to])->whereIn('customer_id', $customerIds)->distinct()->count('loan_account_id');

        return [
            'from' => $from, 'to' => $to, 'collected' => Money::s($total), 'khata_count' => $count,
            'this_week' => Money::s(Money::p($b->this_week)), 'old_thakit' => Money::s(Money::p($b->old_thakit)),
            'advance' => Money::s(Money::p($b->advance)), 'penalty' => Money::s(Money::p($b->penalty)), 'old_khata' => Money::s(Money::p($b->old_khata)),
        ];
    }

    /** Collection day, the days after it, the week total and the cash left in hand. */
    private function days(Carbon $start, Carbon $end, $customerIds, $u, int $loansGivenCash): array
    {
        $s = $start->toDateString();
        $e = $end->toDateString();
        $restFrom = $start->copy()->addDay()->toDateString();

        // ---- collection day: who was still behind on this week's installment when the day ended
        $paidBy = '(select coalesce(sum(pa.amount),0) from payment_allocations pa join payments p on p.id = pa.payment_id'
            . ' where pa.loan_installment_id = loan_installments.id and p.status = ? and p.payment_date <= ?)';
        $inst = LoanInstallment::query()
            ->join('loan_accounts', 'loan_accounts.id', '=', 'loan_installments.loan_account_id')
            ->whereBetween('loan_installments.due_date', [$s, $e])->whereIn('loan_accounts.customer_id', $customerIds)
            ->selectRaw('loan_installments.loan_account_id as lid, loan_installments.expected_amount - loan_installments.waived_amount - loan_installments.advance_applied as need')
            ->selectRaw("$paidBy as paid_by", ['completed', $s])
            ->get()->groupBy('lid')
            ->map(fn ($g) => max(0, $g->sum(fn ($i) => Money::p($i->need) - Money::p($i->paid_by))));
        $day = $this->breakdown($s, $s, $customerIds, $s, $e) + [
            'date' => $s,
            'khata_due' => $inst->count(),
            'khata_paid' => $inst->filter(fn ($left) => $left === 0)->count(),
            'thakit_count' => $inst->filter(fn ($left) => $left > 0)->count(),
            'thakit_amount' => Money::s($inst->sum()),
        ];

        // ---- the following days: late payers (थकीत वसुली) with names
        $rest = $this->breakdown($restFrom, $e, $customerIds, $s, $e);
        $rest['payers'] = PaymentAllocation::query()
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->join('loan_accounts', 'loan_accounts.id', '=', 'payments.loan_account_id')
            ->join('customers', 'customers.id', '=', 'payments.customer_id')
            ->leftJoin('loan_installments', 'loan_installments.id', '=', 'payment_allocations.loan_installment_id')
            ->where('payments.status', 'completed')->whereBetween('payments.payment_date', [$restFrom, $e])
            ->whereIn('payments.customer_id', $customerIds)
            ->groupBy('payments.loan_account_id', 'loan_accounts.khata_no', 'customers.name')
            ->selectRaw('payments.loan_account_id as id, loan_accounts.khata_no, customers.name, sum(payment_allocations.amount) as amount, max(payments.payment_date) as last_date')
            ->selectRaw("sum(case when payment_allocations.type = 'installment' and loan_installments.due_date < payments.payment_date then payment_allocations.amount else 0 end) as thakit")
            ->orderByDesc('last_date')->get()
            ->map(fn ($x) => ['id' => (int) $x->id, 'khata_no' => $x->khata_no, 'name' => $x->name, 'date' => $x->last_date,
                'amount' => Money::s(Money::p($x->amount)), 'thakit' => Money::s(Money::p($x->thakit))])->values();

        $total = Money::p($day['collected']) + Money::p($rest['collected']);

        // ---- cash in hand for the week: collected − loans given − expenses (owners / managers only)
        $cash = null;
        if (!$u->isRecovery() && $u->hasPermission('cash.view')) {
            $exp = Money::p(Expense::whereBetween('expense_date', [$s, $e])->sum('amount'));
            $cash = [
                'collected' => Money::s($total), 'loans_given' => Money::s($loansGivenCash), 'expenses' => Money::s($exp),
                'expense_count' => Expense::whereBetween('expense_date', [$s, $e])->count(),
                'available' => Money::s($total - $loansGivenCash - $exp),
            ];
        }

        return ['collection_day' => $day, 'rest' => $rest, 'week_total' => Money::s($total), 'cash' => $cash];
    }

    public function weekly(Request $r)
    {
        $r->validate(['week_start' => 'nullable|date_format:Y-m-d']);
        $u = $this->user($r);
        $day = (int) FinanceSetting::get('collection_weekday', 2);
        $start = $this->weekStart($r->filled('week_start') ? Carbon::parse($r->query('week_start')) : now(), $day);
        $end = $start->copy()->addDays(6);
        $s = $start->toDateString();
        $e = $end->toDateString();
        $customerIds = Scope::customerIds($u);

        // installments falling due inside the week, per khata
        $inst = LoanInstallment::query()
            ->join('loan_accounts', 'loan_accounts.id', '=', 'loan_installments.loan_account_id')
            ->whereBetween('loan_installments.due_date', [$s, $e])
            ->whereIn('loan_accounts.customer_id', $customerIds)
            ->selectRaw('loan_installments.loan_account_id as lid, sum(loan_installments.expected_amount) as due, sum(loan_installments.paid_amount) as paid, sum(loan_installments.expected_amount - loan_installments.paid_amount - loan_installments.waived_amount) as remaining, min(loan_installments.number) as num')
            ->groupBy('loan_installments.loan_account_id')->get()->keyBy('lid');

        // cash actually received inside the week (any purpose)
        $pay = Payment::query()->where('status', 'completed')->whereBetween('payment_date', [$s, $e])->whereIn('customer_id', $customerIds);
        $received = (clone $pay)->selectRaw('loan_account_id as lid, sum(amount) as amt')->groupBy('loan_account_id')->pluck('amt', 'lid');
        $payIds = (clone $pay)->select('id');
        $advDeposit = Money::p(PaymentAllocation::where('type', 'advance_deposit')->whereIn('payment_id', $payIds)->sum('amount'));
        $penaltyPaid = Money::p(PaymentAllocation::where('type', 'penalty')->whereIn('payment_id', $payIds)->sum('amount'));

        // khata given during the week (disbursement day is usually the day before collection day)
        $given = Scope::loans(LoanAccount::query(), $u)->whereBetween('disbursement_date', [$s, $e])->with('customer')->orderBy('disbursement_date')->orderBy('id')->get();
        $givenRows = $given->map(fn ($l) => [
            'id' => $l->id, 'khata_no' => $l->khata_no, 'customer_id' => $l->customer_id, 'customer_name' => $l->customer?->name,
            'disbursement_date' => $l->disbursement_date->toDateString(),
            'cash_given' => Money::s(Money::p($l->principal_amount) - Money::p($l->processing_charges) - Money::p($l->additional_charges)),
            'total_repayment' => $l->total_repayment, 'weekly_amount' => $l->weekly_amount, 'installments_count' => $l->installments_count,
            'first_installment_date' => $l->first_installment_date->toDateString(),
        ])->values();

        $ids = $inst->keys()->merge($received->keys())->unique()->values();
        $loans = $ids->isEmpty() ? collect() : Scope::loans(LoanMetrics::query(), $u)->whereIn('loan_accounts.id', $ids)
            ->with(['customer.address', 'customer.assignment.recovery'])->get();

        $rows = $loans->map(function ($l) use ($inst, $received) {
            $c = Present::loan($l);
            $i = $inst[$l->id] ?? null;
            $due = $i ? Money::p($i->due) : 0;
            $left = $i ? max(0, Money::p($i->remaining)) : 0;
            $c['week'] = [
                'due' => Money::s($due),
                'paid' => Money::s(max(0, $due - $left)),
                'remaining' => Money::s($left),
                'received' => Money::s(Money::p($received[$l->id] ?? 0)),
                'installment_no' => $i?->num,
                'state' => $due === 0 ? 'none' : ($left === 0 ? 'paid' : ($left < $due ? 'partial' : 'pending')),
            ];
            return $c;
        });

        $filter = $r->query('filter', 'all');
        if ($filter === 'pending') {
            $rows = $rows->filter(fn ($c) => in_array($c['week']['state'], ['pending', 'partial'], true));
        } elseif ($filter === 'paid') {
            $rows = $rows->filter(fn ($c) => $c['week']['state'] === 'paid' || Money::p($c['week']['received']) > 0);
        }
        if ($sq = mb_strtolower(trim((string) $r->query('q')))) {
            $rows = $rows->filter(fn ($c) => str_contains(mb_strtolower(($c['customer']['name'] ?? '') . ' ' . $c['khata_no']), $sq));
        }
        // customers still owing this week first, then by weeks left (fewest first)
        $order = ['pending' => 0, 'partial' => 1, 'paid' => 2, 'none' => 3];
        $rows = $rows->sort(fn ($a, $b) => ($order[$a['week']['state']] <=> $order[$b['week']['state']])
            ?: ($a['weeks_left'] <=> $b['weeks_left']) ?: ($a['id'] <=> $b['id']))->values();

        $all = $loans->map(fn ($l) => $inst[$l->id] ?? null)->filter();
        $dueTotal = $all->sum(fn ($i) => Money::p($i->due));
        $leftTotal = $all->sum(fn ($i) => max(0, Money::p($i->remaining)));
        // still unpaid from weeks before this one (not part of this week's own due)
        $carry = Money::p(LoanInstallment::query()
            ->join('loan_accounts', 'loan_accounts.id', '=', 'loan_installments.loan_account_id')
            ->where('loan_accounts.status', 'active')->whereIn('loan_accounts.customer_id', $customerIds)
            ->where('loan_installments.due_date', '<', $s)
            ->sum(DB::raw('loan_installments.expected_amount - loan_installments.paid_amount - loan_installments.waived_amount')));

        return response()->json([
            'success' => true,
            'data' => $rows,
            'summary' => [
                'expected' => Money::s($dueTotal),
                'collected' => Money::s(Money::p((clone $pay)->sum('amount'))),
                'pending' => Money::s($leftTotal),
                'carry_pending' => Money::s($carry),
                'advance_deposited' => Money::s($advDeposit),
                'penalty_collected' => Money::s($penaltyPaid),
                'khata_due' => $all->count(),
                'khata_paid' => $loans->filter(fn ($l) => ($i = $inst[$l->id] ?? null) && max(0, Money::p($i->remaining)) === 0)->count(),
                'khata_pending' => $loans->filter(fn ($l) => ($i = $inst[$l->id] ?? null) && max(0, Money::p($i->remaining)) > 0)->count(),
                'loans_given_count' => $given->count(),
                'loans_given_cash' => Money::s($givenRows->sum(fn ($g) => Money::p($g['cash_given']))),
                'loans_given_repayment' => Money::s($givenRows->sum(fn ($g) => Money::p($g['total_repayment']))),
            ],
            'loans_given' => $givenRows,
            'days' => $this->days($start, $end, $customerIds, $u, $givenRows->sum(fn ($g) => Money::p($g['cash_given']))),
            'week' => [
                'start' => $s, 'end' => $e, 'prev' => $start->copy()->subWeek()->toDateString(), 'next' => $start->copy()->addWeek()->toDateString(),
                'is_current' => $this->weekStart(now(), $day)->toDateString() === $s, 'weekday' => $day,
            ],
        ]);
    }
}
