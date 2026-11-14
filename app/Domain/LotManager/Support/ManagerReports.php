<?php

namespace App\Domain\LotManager\Support;

use App\Domain\LotManager\Enums\CustomerSource;
use App\Domain\LotManager\Enums\ExpenseCategory;
use App\Domain\LotManager\Enums\InstalmentStatus;
use App\Domain\LotManager\Enums\OrderStatus;
use App\Domain\LotManager\Models\Commission;
use App\Domain\LotManager\Models\Consignment;
use App\Domain\LotManager\Models\Instalment;
use App\Domain\LotManager\Models\LotCustomer;
use App\Domain\LotManager\Models\LotExpense;
use App\Domain\LotManager\Models\OrderPayment;
use App\Domain\LotManager\Models\SalesOrder;
use App\Domain\LotManager\Models\VehicleCost;
use App\Domain\LotManager\Models\WalkIn;
use App\Domain\Lots\Models\Lot;
use App\Domain\Lots\Models\LotMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Sales Manager reports (TDD M19): sales and profit by month, outstanding balances, walk-ins by
 * source with conversion, staff performance, and (Pro) profit and loss and expenses by category.
 * Each returns the same shape so one page and one Excel export serve them all. Money is whole naira here.
 * A consigned car's costs include what its owner gets (Consignment::payout_amount).
 *
 * @phpstan-type Column array{key: string, label: string, money?: bool, percent?: bool}
 * @phpstan-type Report array{title: string, columns: list<Column>, rows: list<array<string, mixed>>, totals: array<string, mixed>|null}
 */
final class ManagerReports
{
    public const TYPES = ['sales' => 'Sales and profit', 'profit-loss' => 'Profit and loss', 'expenses' => 'Expenses', 'balances' => 'Balances', 'walk-ins' => 'Walk-ins', 'staff' => 'Staff'];

    /** Reports that need the plan with car costs (Pro). */
    public const PRO_TYPES = ['profit-loss', 'expenses', 'staff'];

    public const PERIODS = ['30d' => 'Last 30 days', '90d' => 'Last 90 days', 'year' => 'This year', 'last-year' => 'Last year'];

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} local start and end of the period, as UTC */
    public static function range(Lot $lot, string $period): array
    {
        $now = CarbonImmutable::now($lot->timezone);

        [$from, $to] = match ($period) {
            '30d' => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
            '90d' => [$now->subDays(89)->startOfDay(), $now->endOfDay()],
            'last-year' => [$now->subYear()->startOfYear(), $now->subYear()->endOfYear()],
            default => [$now->startOfYear(), $now->endOfDay()],
        };

        return [$from->utc(), $to->utc()];
    }

    /** @return Report */
    public static function sales(Lot $lot, string $period, bool $withProfit): array
    {
        [$from, $to] = self::range($lot, $period);
        $tz = $lot->timezone;
        $month = fn ($date) => $date->copy()->setTimezone($tz)->format('Y-m');

        $delivered = SalesOrder::query()->where('status', OrderStatus::Delivered)->whereBetween('delivered_at', [$from, $to])->get();
        $costs = $withProfit ? self::carCosts($delivered) : collect();
        $received = OrderPayment::query()->where('lot_id', $lot->id)->whereNull('voided_at')->whereBetween('paid_at', [$from, $to])->get();

        $months = [];
        for ($m = $from->setTimezone($tz)->startOfMonth(); $m->lte($to->setTimezone($tz)); $m = $m->addMonth()) {
            $months[$m->format('Y-m')] = ['month' => $m->format('M Y'), 'cars' => 0, 'revenue' => 0, 'received' => 0, 'costs' => 0, 'profit' => 0];
        }

        foreach ($delivered as $o) {
            $key = $month($o->delivered_at);
            if (! isset($months[$key])) {
                continue;
            }
            $revenue = $o->agreed_price - $o->discount;
            $cost = (int) ($costs[$o->vehicle_id] ?? 0);
            $months[$key]['cars']++;
            $months[$key]['revenue'] += intdiv($revenue, 100);
            $months[$key]['costs'] += intdiv($cost, 100);
            $months[$key]['profit'] += intdiv($revenue - $cost, 100);
        }

        foreach ($received as $p) {
            $key = $month($p->paid_at);
            if (isset($months[$key])) {
                $months[$key]['received'] += intdiv($p->amount, 100);
            }
        }

        $columns = [
            ['key' => 'month', 'label' => 'Month'],
            ['key' => 'cars', 'label' => 'Cars sold'],
            ['key' => 'revenue', 'label' => 'Sales', 'money' => true],
            ['key' => 'received', 'label' => 'Money received', 'money' => true],
        ];
        if ($withProfit) {
            $columns[] = ['key' => 'costs', 'label' => 'Car costs', 'money' => true];
            $columns[] = ['key' => 'profit', 'label' => 'Profit', 'money' => true];
        }

        $rows = array_values(array_reverse($months));
        if (! $withProfit) {
            $rows = array_map(fn ($r) => array_diff_key($r, ['costs' => 1, 'profit' => 1]), $rows);
        }

        return ['title' => 'Sales and profit', 'columns' => $columns, 'rows' => $rows, 'totals' => self::totals($rows, $columns)];
    }

    /**
     * Each delivered order's car costs, including a consigned car's owner payout, keyed by vehicle id.
     *
     * @param  Collection<int, SalesOrder>  $orders
     * @return Collection<int|string, int>
     */
    private static function carCosts($orders)
    {
        $costs = VehicleCost::query()->whereIn('vehicle_id', $orders->pluck('vehicle_id'))->selectRaw('vehicle_id, sum(amount) as total')->groupBy('vehicle_id')->pluck('total', 'vehicle_id')
            ->map(fn ($total) => (int) $total);
        $payouts = Consignment::query()->whereIn('sales_order_id', $orders->pluck('id'))->whereNotNull('payout_amount')->pluck('payout_amount', 'vehicle_id');
        foreach ($payouts as $vehicleId => $payout) {
            $costs[$vehicleId] = (int) ($costs[$vehicleId] ?? 0) + (int) $payout;
        }

        return $costs;
    }

    /**
     * The whole business by month: sales, what the cars cost (owner payouts included), commissions, the shop's
     * expenses, and what is left. Pro only.
     *
     * @return Report
     */
    public static function profitAndLoss(Lot $lot, string $period): array
    {
        [$from, $to] = self::range($lot, $period);
        $tz = $lot->timezone;
        $localFrom = $from->setTimezone($tz);
        $localTo = $to->setTimezone($tz);

        $delivered = SalesOrder::query()->where('status', OrderStatus::Delivered)->whereBetween('delivered_at', [$from, $to])->get();
        $costs = self::carCosts($delivered);
        $commissions = Commission::query()->whereIn('sales_order_id', $delivered->pluck('id'))->selectRaw('sales_order_id, sum(amount) as total')->groupBy('sales_order_id')->pluck('total', 'sales_order_id');
        $expenses = self::expensesBetween($localFrom, $localTo)->get(['spent_on', 'amount']);

        $months = [];
        for ($m = $localFrom->startOfMonth(); $m->lte($localTo); $m = $m->addMonth()) {
            $months[$m->format('Y-m')] = ['month' => $m->format('M Y'), 'cars' => 0, 'revenue' => 0, 'costs' => 0, 'commissions' => 0, 'gross' => 0, 'expenses' => 0, 'net' => 0];
        }

        foreach ($delivered as $o) {
            $key = $o->delivered_at?->copy()->setTimezone($tz)->format('Y-m');
            if ($key === null || ! isset($months[$key])) {
                continue;
            }
            $months[$key]['cars']++;
            $months[$key]['revenue'] += $o->agreed_price - $o->discount;
            $months[$key]['costs'] += (int) ($costs[$o->vehicle_id] ?? 0);
            $months[$key]['commissions'] += (int) ($commissions[$o->id] ?? 0);
        }

        foreach ($expenses as $e) {
            $key = $e->spent_on->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]['expenses'] += $e->amount;
            }
        }

        // Sum in kobo, then show whole naira.
        $rows = array_map(function (array $r): array {
            $gross = $r['revenue'] - $r['costs'] - $r['commissions'];

            return [
                'month' => $r['month'],
                'cars' => $r['cars'],
                'revenue' => intdiv($r['revenue'], 100),
                'costs' => intdiv($r['costs'], 100),
                'commissions' => intdiv($r['commissions'], 100),
                'gross' => intdiv($gross, 100),
                'expenses' => intdiv($r['expenses'], 100),
                'net' => intdiv($gross - $r['expenses'], 100),
            ];
        }, array_values(array_reverse($months)));

        $columns = [
            ['key' => 'month', 'label' => 'Month'],
            ['key' => 'cars', 'label' => 'Cars sold'],
            ['key' => 'revenue', 'label' => 'Sales', 'money' => true],
            ['key' => 'costs', 'label' => 'Car costs', 'money' => true],
            ['key' => 'commissions', 'label' => 'Commissions', 'money' => true],
            ['key' => 'gross', 'label' => 'Profit on cars', 'money' => true],
            ['key' => 'expenses', 'label' => 'Shop expenses', 'money' => true],
            ['key' => 'net', 'label' => 'Net profit', 'money' => true],
        ];

        return ['title' => 'Profit and loss', 'columns' => $columns, 'rows' => $rows, 'totals' => self::totals($rows, $columns)];
    }

    /** The shop's running costs by category, with each one's share. Pro only. @return Report */
    public static function expenses(Lot $lot, string $period): array
    {
        [$from, $to] = self::range($lot, $period);
        $tz = $lot->timezone;
        $byCategory = self::expensesBetween($from->setTimezone($tz), $to->setTimezone($tz))
            ->selectRaw('category, count(*) as n, sum(amount) as total')->groupBy('category')->get();
        $all = (int) $byCategory->sum(fn (LotExpense $row) => (int) $row->getRawOriginal('total'));

        // Raw values: the model casts `category` to its enum.
        $rows = $byCategory->map(fn (LotExpense $row) => [
            'category' => ExpenseCategory::tryFrom((string) $row->getRawOriginal('category'))?->label() ?? (string) $row->getRawOriginal('category'),
            'count' => (int) $row->getRawOriginal('n'),
            'amount' => intdiv((int) $row->getRawOriginal('total'), 100),
            'share' => $all > 0 ? round((int) $row->getRawOriginal('total') / $all * 100, 1) : 0,
        ])->sortByDesc('amount')->values()->all();

        $columns = [
            ['key' => 'category', 'label' => 'Category'],
            ['key' => 'count', 'label' => 'Entries'],
            ['key' => 'amount', 'label' => 'Spent', 'money' => true],
            ['key' => 'share', 'label' => 'Share', 'percent' => true],
        ];
        $totals = self::totals($rows, $columns);
        if ($totals !== null) {
            $totals['share'] = 100;
        }

        return ['title' => 'Expenses by category', 'columns' => $columns, 'rows' => $rows, 'totals' => $totals];
    }

    /**
     * Expenses on the seller's local dates from..to. The end is exclusive of the next day, so a date stored with a
     * time (SQLite) still counts on its last day.
     *
     * @return Builder<LotExpense>
     */
    public static function expensesBetween(CarbonImmutable $from, CarbonImmutable $to)
    {
        return LotExpense::query()->where('spent_on', '>=', $from->toDateString())->where('spent_on', '<', $to->addDay()->toDateString());
    }

    /** @return Report */
    public static function balances(Lot $lot): array
    {
        $orders = SalesOrder::query()->whereIn('status', OrderStatus::open())->where('balance', '>', 0)
            ->with(['customer', 'vehicle.make', 'vehicle.model'])->orderByDesc('balance')->get();
        $instalments = Instalment::query()->whereIn('sales_order_id', $orders->pluck('id'))->where('status', '!=', InstalmentStatus::Paid)
            ->orderBy('sequence')->get()->groupBy('sales_order_id');

        $rows = $orders->map(function (SalesOrder $o) use ($instalments) {
            $plan = $instalments->get($o->id, collect());
            $next = $plan->first();

            return [
                'order' => $o->order_no,
                'customer' => $o->customer->name ?? '',
                'car' => $o->vehicle?->title() ?? '',
                'total' => intdiv($o->total(), 100),
                'paid' => intdiv($o->total_paid, 100),
                'balance' => intdiv($o->balance, 100),
                'next_due' => $next ? $next->due_date->format('j M Y') : '',
                'overdue' => intdiv((int) $plan->where('status', InstalmentStatus::Overdue)->sum(fn (Instalment $i) => $i->remaining()), 100),
                'status' => $o->status->label(),
            ];
        })->values()->all();

        $columns = [
            ['key' => 'order', 'label' => 'Order'],
            ['key' => 'customer', 'label' => 'Customer'],
            ['key' => 'car', 'label' => 'Car'],
            ['key' => 'total', 'label' => 'Price', 'money' => true],
            ['key' => 'paid', 'label' => 'Paid', 'money' => true],
            ['key' => 'balance', 'label' => 'Balance', 'money' => true],
            ['key' => 'next_due', 'label' => 'Next instalment'],
            ['key' => 'overdue', 'label' => 'Overdue', 'money' => true],
            ['key' => 'status', 'label' => 'Status'],
        ];

        return ['title' => 'Outstanding balances', 'columns' => $columns, 'rows' => $rows, 'totals' => self::totals($rows, $columns)];
    }

    /** Walk-ins by where the customer came from, and how many went on to order. @return Report */
    public static function walkIns(Lot $lot, string $period): array
    {
        [$from, $to] = self::range($lot, $period);
        $visits = WalkIn::query()->whereBetween('visited_at', [$from, $to])->get(['lot_customer_id', 'visited_at']);
        $customers = LotCustomer::withTrashed()->whereIn('id', $visits->pluck('lot_customer_id')->unique())->pluck('source', 'id');
        // A walk-in converts when that customer has an order created after their first visit in the period.
        $firstVisit = $visits->groupBy('lot_customer_id')->map(fn ($v) => $v->min('visited_at'));
        $ordered = SalesOrder::query()->whereIn('lot_customer_id', $firstVisit->keys())->where('status', '!=', OrderStatus::Cancelled)->get(['lot_customer_id', 'created_at'])
            ->filter(fn ($o) => $o->created_at >= $firstVisit[$o->lot_customer_id])->pluck('lot_customer_id')->unique()->flip();

        $rows = [];
        foreach (CustomerSource::cases() as $source) {
            $ids = $customers->filter(fn ($s) => ($s instanceof CustomerSource ? $s : CustomerSource::tryFrom((string) $s)) === $source)->keys();
            if ($ids->isEmpty()) {
                continue;
            }
            $count = $visits->whereIn('lot_customer_id', $ids)->count();
            $people = $ids->count();
            $bought = $ids->filter(fn ($id) => $ordered->has($id))->count();
            $rows[] = ['source' => $source->label(), 'walk_ins' => $count, 'customers' => $people, 'orders' => $bought, 'conversion' => $people ? round($bought / $people * 100, 1) : 0];
        }
        usort($rows, fn ($a, $b) => $b['walk_ins'] <=> $a['walk_ins']);

        $columns = [
            ['key' => 'source', 'label' => 'Came from'],
            ['key' => 'walk_ins', 'label' => 'Walk-ins'],
            ['key' => 'customers', 'label' => 'Customers'],
            ['key' => 'orders', 'label' => 'Ordered'],
            ['key' => 'conversion', 'label' => 'Conversion', 'percent' => true],
        ];
        $totals = self::totals($rows, $columns);
        if ($totals !== null) {
            $totals['conversion'] = $totals['customers'] ? round($totals['orders'] / $totals['customers'] * 100, 1) : 0;
        }

        return ['title' => 'Walk-ins by source', 'columns' => $columns, 'rows' => $rows, 'totals' => $totals];
    }

    /** @return Report */
    public static function staff(Lot $lot, string $period): array
    {
        [$from, $to] = self::range($lot, $period);
        $walkIns = WalkIn::query()->whereBetween('visited_at', [$from, $to])->selectRaw('staff_id, count(*) as n')->groupBy('staff_id')->pluck('n', 'staff_id');
        $orders = SalesOrder::query()->whereBetween('created_at', [$from, $to])->where('status', '!=', OrderStatus::Cancelled)->get(['staff_id', 'status', 'agreed_price', 'discount']);
        $delivered = SalesOrder::query()->where('status', OrderStatus::Delivered)->whereBetween('delivered_at', [$from, $to])->get(['staff_id', 'agreed_price', 'discount']);
        $payments = OrderPayment::query()->where('lot_id', $lot->id)->whereNull('voided_at')->where('amount', '>', 0)->whereBetween('paid_at', [$from, $to])
            ->selectRaw('received_by, sum(amount) as total')->groupBy('received_by')->pluck('total', 'received_by');

        $rows = LotMember::query()->where('lot_id', $lot->id)->with('user')->get()->map(fn (LotMember $m) => [
            'name' => $m->user->name ?? $m->user->phone,
            'role' => $m->role->label(),
            'walk_ins' => (int) ($walkIns[$m->user_id] ?? 0),
            'orders' => $orders->where('staff_id', $m->user_id)->count(),
            'sold' => $delivered->where('staff_id', $m->user_id)->count(),
            'sales' => intdiv((int) $delivered->where('staff_id', $m->user_id)->sum(fn ($o) => $o->agreed_price - $o->discount), 100),
            'collected' => intdiv((int) ($payments[$m->user_id] ?? 0), 100),
        ])->sortByDesc('sales')->values()->all();

        $columns = [
            ['key' => 'name', 'label' => 'Staff'],
            ['key' => 'role', 'label' => 'Role'],
            ['key' => 'walk_ins', 'label' => 'Walk-ins logged'],
            ['key' => 'orders', 'label' => 'Orders opened'],
            ['key' => 'sold', 'label' => 'Cars sold'],
            ['key' => 'sales', 'label' => 'Sales', 'money' => true],
            ['key' => 'collected', 'label' => 'Money collected', 'money' => true],
        ];

        return ['title' => 'Staff performance', 'columns' => $columns, 'rows' => $rows, 'totals' => self::totals($rows, $columns)];
    }

    /**
     * Sums the numeric columns; the first column reads "Total".
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{key: string, label: string, money?: bool, percent?: bool}>  $columns
     * @return array<string, mixed>|null
     */
    private static function totals(array $rows, array $columns): ?array
    {
        if ($rows === []) {
            return null;
        }

        $totals = [];
        foreach ($columns as $i => $c) {
            $numeric = is_int($rows[0][$c['key']] ?? null) && ! ($c['percent'] ?? false);
            $totals[$c['key']] = $i === 0 ? 'Total' : ($numeric ? array_sum(array_column($rows, $c['key'])) : '');
        }

        return $totals;
    }
}
