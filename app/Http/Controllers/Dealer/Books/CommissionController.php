<?php

namespace App\Http\Controllers\Dealer\Books;

use App\Domain\LotManager\Actions\PayCommission;
use App\Domain\LotManager\Actions\SetCommissionRule;
use App\Domain\LotManager\Enums\CommissionStatus;
use App\Domain\LotManager\Enums\CommissionType;
use App\Domain\LotManager\Enums\PaymentMethod;
use App\Domain\LotManager\Models\Commission;
use App\Domain\Lots\Models\Lot;
use App\Domain\Lots\Models\LotMember;
use App\Domain\Support\Fields;
use App\Domain\Support\Input;
use App\Domain\Support\Money;
use App\Domain\Support\PhoneNumber;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Commissions for staff (by their rule) and outside agents (agreed per order), worked out when a car is
 * delivered. Owners and managers on Pro see and pay them; only the owner sets the staff rules.
 */
class CommissionController extends Controller
{
    public function index(Request $request, Lot $lot): Response
    {
        Gate::authorize('viewCosts', $lot);

        $tab = Input::query($request, 'tab') === 'paid' ? 'paid' : 'due';
        $status = $tab === 'paid' ? CommissionStatus::Paid : CommissionStatus::Due;
        $list = Commission::query()->where('status', $status)->with(['order.vehicle.make', 'order.vehicle.model'])
            ->orderByDesc($tab === 'paid' ? 'paid_at' : 'created_at')->paginate(30)->withQueryString();
        $tz = $lot->timezone;

        return Inertia::render('Dealer/Books/Commissions', [
            'tab' => $tab,
            'totalDue' => Money::format((int) Commission::query()->where('status', CommissionStatus::Due)->sum('amount')),
            'commissions' => $list->through(fn (Commission $c) => [
                'ulid' => $c->ulid,
                'payee' => $c->payee_name,
                'kind' => $c->payee_type === Commission::AGENT ? 'Agent' : 'Staff',
                'phone' => $c->payee_phone ? PhoneNumber::display($c->payee_phone) : null,
                'amount' => $c->money(),
                'basis' => $c->basis,
                'order_no' => $c->order?->order_no,
                'order_url' => $c->order ? route('dealer.manager.orders.show', [$lot, $c->order]) : null,
                'car' => $c->order?->vehicle?->title(),
                'date' => ($c->paid_at ?? $c->created_at)?->copy()->setTimezone($tz)->format('j M Y'),
                'method' => $c->paid_method?->label(),
            ]),
            'staff' => LotMember::query()->where('lot_id', $lot->id)->with('user')->orderBy('id')->get()->map(fn (LotMember $m) => [
                'id' => $m->id,
                'name' => $m->user->name ?? PhoneNumber::display($m->user?->phone),
                'role' => $m->role->label(),
                'type' => ($m->commission_type ?? CommissionType::None)->value,
                // Percentages as typed ("1.5"), fixed amounts in whole naira.
                'value' => match ($m->commission_type ?? CommissionType::None) {
                    CommissionType::None => '',
                    CommissionType::Fixed => (string) intdiv($m->commission_value, 100),
                    default => rtrim(rtrim(number_format($m->commission_value / 100, 2, '.', ''), '0'), '.'),
                },
                'label' => $m->commissionLabel(),
            ]),
            'types' => CommissionType::options(),
            'methods' => SupplierController::methods(),
            'canSetRules' => $request->user()->can('manageStaff', $lot),
        ])->withViewData(['meta' => ['title' => 'Commissions', 'robots' => 'noindex']]);
    }

    public function rule(Request $request, Lot $lot, SetCommissionRule $set): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        Gate::authorize('manageStaff', $lot);

        $type = CommissionType::tryFrom(Input::text($request, 'type'));
        $request->merge(['value' => $type === CommissionType::Fixed ? Fields::cleanMoney($request->input('value')) : $request->input('value')]);
        $data = $request->validate([
            'member' => ['required', 'integer', Rule::exists('lot_members', 'id')->where('lot_id', $lot->id)],
            'type' => ['required', Rule::enum(CommissionType::class)],
            'value' => match ($type) {
                CommissionType::Fixed => Fields::money(),
                CommissionType::PercentSale, CommissionType::PercentProfit => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:50'],
                default => ['nullable'],
            },
        ]);

        $member = LotMember::query()->where('lot_id', $lot->id)->findOrFail($data['member']);
        $type = CommissionType::from($data['type']);
        $value = match ($type) {
            CommissionType::Fixed => Money::fromMajor((int) $data['value']),
            CommissionType::None => 0,
            default => (int) round((float) $data['value'] * 100),
        };
        $set->run($member, $request->user(), $type, $value);

        return back()->with('success', 'Commission saved. It applies to cars delivered from now on.');
    }

    public function pay(Request $request, Lot $lot, Commission $commission, PayCommission $pay): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $data = $request->validate(['method' => ['required', Rule::in(array_column(SupplierController::methods(), 'value'))]]);
        $pay->run($commission, $request->user(), PaymentMethod::from($data['method']));

        return back()->with('success', 'Marked paid.');
    }
}
