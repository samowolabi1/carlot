<?php

namespace App\Http\Controllers\Dealer\Books;

use App\Domain\Inventory\Models\Vehicle;
use App\Domain\LotManager\Actions\EndConsignment;
use App\Domain\LotManager\Actions\PayConsignor;
use App\Domain\LotManager\Actions\StartConsignment;
use App\Domain\LotManager\Enums\ConsignmentDeal;
use App\Domain\LotManager\Enums\ConsignmentStatus;
use App\Domain\LotManager\Enums\PaymentMethod;
use App\Domain\LotManager\Models\Consignment;
use App\Domain\LotManager\Support\Profit;
use App\Domain\Lots\Models\Lot;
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

/** Cars sold on behalf of their owners: the list, each owner's statement, returning a car and paying its owner (Pro). */
class ConsignmentController extends Controller
{
    public function index(Request $request, Lot $lot): Response
    {
        Gate::authorize('viewCosts', $lot);

        $tab = in_array(Input::query($request, 'tab'), ['sold', 'closed'], true) ? Input::query($request, 'tab') : 'active';
        $statuses = match ($tab) {
            'sold' => [ConsignmentStatus::Sold],
            'closed' => [ConsignmentStatus::PaidOut, ConsignmentStatus::Returned],
            default => [ConsignmentStatus::Active],
        };
        $list = Consignment::query()->whereIn('status', $statuses)->with(['vehicle.make', 'vehicle.model'])->latest('id')->paginate(30)->withQueryString();

        return Inertia::render('Dealer/Books/Consignments', [
            'tab' => $tab,
            'counts' => [
                'active' => Consignment::query()->where('status', ConsignmentStatus::Active)->count(),
                'sold' => Consignment::query()->where('status', ConsignmentStatus::Sold)->count(),
            ],
            'owedToOwners' => Money::format((int) Consignment::query()->where('status', ConsignmentStatus::Sold)->sum('payout_amount')),
            'consignments' => $list->through(fn (Consignment $c) => self::row($lot, $c)),
        ])->withViewData(['meta' => ['title' => 'Consignments', 'robots' => 'noindex']]);
    }

    public function store(Request $request, Lot $lot, Vehicle $vehicle, StartConsignment $start): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $deal = ConsignmentDeal::tryFrom(Input::text($request, 'deal'));
        $request->merge(['owner_amount' => Fields::cleanMoney($request->input('owner_amount'))]);
        $data = $request->validate([
            'owner_name' => Fields::personName(),
            'owner_phone' => Fields::phone(required: false),
            'deal' => ['required', Rule::enum(ConsignmentDeal::class)],
            'owner_amount' => $deal === ConsignmentDeal::Fixed ? Fields::money() : ['nullable'],
            'commission_rate' => $deal === ConsignmentDeal::Commission ? ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:90'] : ['nullable'],
            'agreed_on' => ['required', 'date', 'before_or_equal:'.now($lot->timezone)->toDateString()],
            'note' => Fields::text(500),
        ]);

        $consignment = $start->run($vehicle, $request->user(), [
            ...$data,
            'owner_amount' => $deal === ConsignmentDeal::Fixed ? Money::fromMajor((int) $data['owner_amount']) : null,
            'commission_rate' => $deal === ConsignmentDeal::Commission ? (int) round((float) $data['commission_rate'] * 100) : null,
        ]);

        return redirect()->route('dealer.books.consignments.show', [$lot, $consignment])->with('success', 'Marked as a consignment car.');
    }

    public function show(Lot $lot, Consignment $consignment): Response
    {
        Gate::authorize('viewCosts', $lot);
        $consignment->load(['vehicle.make', 'vehicle.model', 'order']);
        $vehicle = $consignment->vehicle;
        $ownCosts = $vehicle ? Profit::costs($vehicle->id) : 0;
        $sale = $consignment->sale_amount;

        return Inertia::render('Dealer/Books/Consignment', [
            'consignment' => [
                ...self::row($lot, $consignment),
                'note' => $consignment->note,
                'agreed_on' => $consignment->agreed_on->format('j M Y'),
                'return_reason' => $consignment->return_reason,
                'returned_on' => $consignment->returned_at?->copy()->setTimezone($lot->timezone)->format('j M Y'),
                'paid_on' => $consignment->paid_out_at?->copy()->setTimezone($lot->timezone)->format('j M Y'),
                'paid_method' => $consignment->paid_method?->label(),
                'paid_reference' => $consignment->paid_reference,
                'order_no' => $consignment->order?->order_no,
                'order_url' => $consignment->order ? route('dealer.manager.orders.show', [$lot, $consignment->order]) : null,
                'costs_url' => $vehicle ? route('dealer.vehicles.costs.index', [$lot, $vehicle]) : null,
                'list_price' => $vehicle?->formattedPrice(),
                // What the owner would get at the list price, before a sale.
                'expected_payout' => $sale === null && $vehicle?->price ? $consignment->money($consignment->payoutFor((int) $vehicle->price)) : null,
                'seller_keeps' => $sale !== null ? $consignment->money($sale - (int) $consignment->payout_amount) : null,
                'own_costs' => $ownCosts > 0 ? $consignment->money($ownCosts) : null,
            ],
            'lot' => ['name' => $lot->name],
            'methods' => SupplierController::methods(),
        ])->withViewData(['meta' => ['title' => 'Consignment · '.$consignment->owner_name, 'robots' => 'noindex']]);
    }

    public function end(Request $request, Lot $lot, Consignment $consignment, EndConsignment $end): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $data = $request->validate(['reason' => Fields::text(200, required: true, min: 3)]);
        $end->run($consignment, $request->user(), $data['reason']);

        return back()->with('success', 'Returned to the owner. The car is off sale.');
    }

    public function pay(Request $request, Lot $lot, Consignment $consignment, PayConsignor $pay): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $data = $request->validate([
            'method' => ['required', Rule::in(array_column(SupplierController::methods(), 'value'))],
            'reference' => Fields::reference(),
        ]);
        $pay->run($consignment, $request->user(), PaymentMethod::from($data['method']), $data['reference'] ?? null);

        return back()->with('success', 'Owner marked paid.');
    }

    /** @return array<string, mixed> */
    public static function row(Lot $lot, Consignment $c): array
    {
        return [
            'ulid' => $c->ulid,
            'owner' => $c->owner_name,
            'owner_phone' => $c->owner_phone ? PhoneNumber::display($c->owner_phone) : null,
            'owner_whatsapp' => $c->owner_phone ? ltrim($c->owner_phone, '+') : null,
            'car' => $c->vehicle?->title() ?: 'Car',
            'terms' => $c->terms(),
            'status' => $c->status->value,
            'status_label' => $c->status->label(),
            'sale' => $c->sale_amount !== null ? $c->money($c->sale_amount) : null,
            'payout' => $c->payout_amount !== null ? $c->money($c->payout_amount) : null,
            'url' => route('dealer.books.consignments.show', [$lot, $c]),
        ];
    }
}
