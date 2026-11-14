<?php

namespace App\Http\Controllers\Dealer\Books;

use App\Domain\LotManager\Actions\RecordSupplierPayment;
use App\Domain\LotManager\Actions\SaveSupplier;
use App\Domain\LotManager\Enums\PaymentMethod;
use App\Domain\LotManager\Enums\SupplierKind;
use App\Domain\LotManager\Models\Supplier;
use App\Domain\LotManager\Models\SupplierPayment;
use App\Domain\LotManager\Models\VehicleCost;
use App\Domain\Lots\Models\Lot;
use App\Domain\Support\Fields;
use App\Domain\Support\Money;
use App\Domain\Support\PhoneNumber;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Suppliers: who cars are bought from, what was bought, and what is still owed to them (Pro, owners and managers). */
class SupplierController extends Controller
{
    public function index(Lot $lot): Response
    {
        Gate::authorize('viewCosts', $lot);

        $owed = VehicleCost::query()->whereNotNull('supplier_id')->selectRaw('supplier_id, sum(owed) as total, count(*) as n')->groupBy('supplier_id')->get()->keyBy('supplier_id');
        $paid = SupplierPayment::query()->whereNull('voided_at')->selectRaw('supplier_id, sum(amount) as total')->groupBy('supplier_id')->pluck('total', 'supplier_id');

        $suppliers = Supplier::query()->orderBy('name')->get()->map(function (Supplier $s) use ($owed, $paid) {
            $balance = (int) ($owed->get($s->id)?->getRawOriginal('total') ?? 0) - (int) ($paid[$s->id] ?? 0);

            return [
                'ulid' => $s->ulid,
                'name' => $s->name,
                'kind' => $s->kind->label(),
                'phone' => $s->phone ? PhoneNumber::display($s->phone) : null,
                'purchases' => (int) ($owed->get($s->id)?->getRawOriginal('n') ?? 0),
                'owed' => $balance,
                'owed_label' => Money::format(abs($balance)),
            ];
        });

        return Inertia::render('Dealer/Books/Suppliers', [
            'suppliers' => $suppliers,
            'totalOwed' => Money::format(max(0, (int) $suppliers->sum(fn ($s) => max(0, $s['owed'])))),
            'kinds' => SupplierKind::options(),
        ])->withViewData(['meta' => ['title' => 'Suppliers', 'robots' => 'noindex']]);
    }

    public function store(Request $request, Lot $lot, SaveSupplier $save): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $supplier = $save->run($lot, $request->user(), $this->validated($request));

        return redirect()->route('dealer.books.suppliers.show', [$lot, $supplier])->with('success', 'Supplier added.');
    }

    public function show(Lot $lot, Supplier $supplier): Response
    {
        Gate::authorize('viewCosts', $lot);

        $costs = VehicleCost::query()->where('supplier_id', $supplier->id)->with(['vehicle.make', 'vehicle.model'])->orderByDesc('incurred_at')->orderByDesc('id')->get();
        $payments = SupplierPayment::query()->where('supplier_id', $supplier->id)->with('creator')->orderByDesc('paid_on')->orderByDesc('id')->get();
        $balance = $supplier->owed();

        return Inertia::render('Dealer/Books/Supplier', [
            'supplier' => [
                'ulid' => $supplier->ulid,
                'name' => $supplier->name,
                'kind' => $supplier->kind->value,
                'kind_label' => $supplier->kind->label(),
                'phone' => $supplier->phone ? PhoneNumber::display($supplier->phone) : null,
                'note' => $supplier->note,
                'owed' => $balance,
                'owed_label' => Money::format(abs($balance)),
                'removable' => $costs->isEmpty() && $payments->isEmpty(),
            ],
            'purchases' => $costs->map(fn (VehicleCost $c) => [
                'ulid' => $c->ulid,
                'car' => $c->vehicle?->title() ?: 'Car',
                'costs_url' => $c->vehicle ? route('dealer.vehicles.costs.index', [$lot, $c->vehicle]) : null,
                'type' => $c->type->label(),
                'amount' => $c->money(),
                'owed' => $c->owed > 0 ? Money::format($c->owed, $c->currency) : null,
                'date' => $c->incurred_at->format('j M Y'),
            ]),
            'payments' => $payments->map(fn (SupplierPayment $p) => [
                'ulid' => $p->ulid,
                'amount' => $p->money(),
                'method' => $p->method->label(),
                'reference' => $p->reference,
                'note' => $p->note,
                'date' => $p->paid_on->format('j M Y'),
                'by' => $p->creator?->name,
                'voided' => $p->voided_at !== null,
                'void_reason' => $p->void_reason,
            ]),
            'kinds' => SupplierKind::options(),
            'methods' => self::methods(),
        ])->withViewData(['meta' => ['title' => $supplier->name, 'robots' => 'noindex']]);
    }

    public function update(Request $request, Lot $lot, Supplier $supplier, SaveSupplier $save): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $save->run($lot, $request->user(), $this->validated($request), $supplier);

        return back()->with('success', 'Supplier saved.');
    }

    public function destroy(Request $request, Lot $lot, Supplier $supplier, SaveSupplier $save): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $save->delete($supplier, $request->user());

        return redirect()->route('dealer.books.suppliers.index', $lot)->with('success', 'Supplier removed.');
    }

    public function pay(Request $request, Lot $lot, Supplier $supplier, RecordSupplierPayment $record): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $request->merge(['amount' => Fields::cleanMoney($request->input('amount'))]);
        $data = $request->validate([
            'amount' => Fields::money(),
            'method' => ['required', Rule::in(array_column(self::methods(), 'value'))],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'reference' => Fields::reference(),
            'note' => Fields::text(500),
        ]);

        $record->run($supplier, $request->user(), [...$data, 'amount' => Money::fromMajor((int) $data['amount'])]);

        return back()->with('success', 'Payment recorded.');
    }

    public function void(Request $request, Lot $lot, SupplierPayment $supplierPayment, RecordSupplierPayment $record): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $data = $request->validate(['reason' => Fields::text(200, required: true, min: 3)]);
        $record->void($supplierPayment, $request->user(), $data['reason']);

        return back()->with('success', 'Payment voided.');
    }

    /** @return array{name: string, phone?: ?string, kind: string, note?: ?string} */
    private function validated(Request $request): array
    {
        /** @var array{name: string, phone?: ?string, kind: string, note?: ?string} $data */
        $data = $request->validate([
            'name' => Fields::businessName(),
            'phone' => Fields::phone(required: false),
            'kind' => ['required', Rule::enum(SupplierKind::class)],
            'note' => Fields::text(500),
        ]);

        return $data;
    }

    /** Ways the seller pays (Paystack is only for buyers' legacy payments). @return list<array{value: string, label: string}> */
    public static function methods(): array
    {
        return array_values(array_filter(PaymentMethod::options(), fn ($o) => $o['value'] !== PaymentMethod::Paystack->value));
    }
}
