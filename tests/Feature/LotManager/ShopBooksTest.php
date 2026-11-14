<?php

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\Inventory\Enums\VehicleStatus;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\LotManager\Enums\CommissionStatus;
use App\Domain\LotManager\Enums\ConsignmentStatus;
use App\Domain\LotManager\Models\Commission;
use App\Domain\LotManager\Models\Consignment;
use App\Domain\LotManager\Models\LotExpense;
use App\Domain\LotManager\Models\SalesOrder;
use App\Domain\LotManager\Models\Supplier;
use App\Domain\LotManager\Models\SupplierPayment;
use App\Domain\LotManager\Models\VehicleCost;
use App\Domain\Lots\Actions\CreateLot;
use App\Domain\Lots\Enums\LotRole;
use App\Domain\Lots\Models\LotMember;
use App\Domain\Lots\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/* The seller's books (Pro): suppliers and what is owed to them, shop expenses, commissions, consignments, profit and loss. */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-10-05 10:00', 'UTC'));
    $this->owner = User::factory()->staff()->create();
    $this->lot = app(CreateLot::class)->run($this->owner, ['name' => 'Prime Motors', 'phone' => '+2348021112233']);
    $this->lot->update(['plan_id' => Plan::where('code', 'pro')->value('id')]);
    $this->car = Vehicle::factory()->available()->create(['lot_id' => $this->lot->id, 'price' => 1_000_000_000]);
    $this->sales = User::factory()->staff()->create(['name' => 'Tunde Bakare']);
    $this->lot->members()->attach($this->sales, ['role' => LotRole::Sales->value, 'accepted_at' => now()]);
    $this->manager = User::factory()->staff()->create();
    $this->lot->members()->attach($this->manager, ['role' => LotRole::Manager->value, 'accepted_at' => now()]);

    // A sale of the car by the sales rep: ₦9.8m less ₦200k discount = ₦9.6m, paid in full.
    $this->sell = function (?Vehicle $car = null): SalesOrder {
        $car ??= $this->car;
        $this->actingAs($this->sales)->post(route('dealer.manager.orders.store', $this->lot), [
            'vehicle' => $car->ulid, 'name' => 'Ada Obi', 'phone' => '08035550101', 'agreed_price' => '9,800,000', 'discount' => '200,000',
        ])->assertSessionHasNoErrors();
        $order = SalesOrder::withoutGlobalScopes()->where('vehicle_id', $car->id)->latest('id')->firstOrFail();
        $this->actingAs($this->owner)->post(route('dealer.manager.orders.payments.store', [$this->lot, $order]), ['amount' => '9,600,000', 'method' => 'transfer'])->assertSessionHasNoErrors();

        return $order->refresh();
    };
    $this->deliver = fn (SalesOrder $order) => $this->actingAs($this->owner)
        ->patch(route('dealer.manager.orders.update', [$this->lot, $order]), ['status' => 'delivered'])->assertSessionHasNoErrors();
    $this->member = fn (User $user) => LotMember::query()->where('lot_id', $this->lot->id)->where('user_id', $user->id)->firstOrFail();
});

it('tracks what is owed to a supplier from purchases and payments', function () {
    $this->actingAs($this->owner)->post(route('dealer.books.suppliers.store', $this->lot), ['name' => 'Cotonou Auto Imports', 'kind' => 'importer', 'phone' => '0803 555 0199'])
        ->assertSessionHasNoErrors();
    $supplier = Supplier::withoutGlobalScopes()->sole();
    expect($supplier->phone)->toBe('+2348035550199');

    // Bought for ₦7.5m, ₦3m still to pay.
    $this->actingAs($this->owner)->post(route('dealer.vehicles.costs.store', [$this->lot, $this->car]), [
        'type' => 'purchase', 'amount' => '7,500,000', 'incurred_at' => '2026-09-20', 'supplier_ulid' => $supplier->ulid, 'owed' => '3,000,000',
    ])->assertSessionHasNoErrors();
    expect(VehicleCost::withoutGlobalScopes()->sole())->supplier_id->toBe($supplier->id)->owed->toBe(300_000_000)
        ->and($supplier->owed())->toBe(300_000_000);

    // Owing more than the cost is refused.
    $this->actingAs($this->owner)->post(route('dealer.vehicles.costs.store', [$this->lot, $this->car]), [
        'type' => 'transport', 'amount' => '100,000', 'incurred_at' => '2026-09-21', 'supplier_ulid' => $supplier->ulid, 'owed' => '200,000',
    ])->assertSessionHasErrors('owed');

    $this->actingAs($this->manager)->post(route('dealer.books.suppliers.payments.store', [$this->lot, $supplier]), ['amount' => '1,000,000', 'method' => 'transfer', 'paid_on' => '2026-10-01', 'reference' => 'TRF/001'])
        ->assertSessionHasNoErrors();
    expect($supplier->owed())->toBe(200_000_000);

    $this->actingAs($this->owner)->get(route('dealer.books.suppliers.index', $this->lot))
        ->assertInertia(fn (Assert $page) => $page->component('Dealer/Books/Suppliers')->where('totalOwed', '₦2,000,000')->where('suppliers.0.owed_label', '₦2,000,000'));
    $this->actingAs($this->owner)->get(route('dealer.books.suppliers.show', [$this->lot, $supplier]))
        ->assertInertia(fn (Assert $page) => $page->component('Dealer/Books/Supplier')->has('purchases', 1)->has('payments', 1)->where('supplier.removable', false));
    $this->actingAs($this->owner)->get(route('dealer.vehicles.costs.index', [$this->lot, $this->car]))
        ->assertInertia(fn (Assert $page) => $page->where('costs.0.supplier', 'Cotonou Auto Imports')->where('costs.0.owed', '₦3,000,000')->has('suppliers', 1));

    // Payments are voided, never deleted; a supplier with history stays.
    $payment = SupplierPayment::withoutGlobalScopes()->sole();
    $this->actingAs($this->owner)->post(route('dealer.books.supplier-payments.void', [$this->lot, $payment]), ['reason' => 'Entered twice'])->assertSessionHasNoErrors();
    expect($supplier->owed())->toBe(300_000_000)
        ->and(AuditLog::where('action', 'supplier.payment_voided')->count())->toBe(1);
    $this->actingAs($this->owner)->delete(route('dealer.books.suppliers.destroy', [$this->lot, $supplier]))->assertSessionHasErrors('supplier');
});

it('records shop expenses with receipts', function () {
    $this->actingAs($this->owner)->post(route('dealer.books.expenses.store', $this->lot), [
        'category' => 'rent', 'amount' => '₦300,000', 'spent_on' => '2026-10-03', 'paid_to' => 'Landlord', 'receipt' => UploadedFile::fake()->create('rent.pdf', 50, 'application/pdf'),
    ])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(route('dealer.books.expenses.store', $this->lot), ['category' => 'power', 'amount' => '45,000', 'spent_on' => '2026-10-04'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(route('dealer.books.expenses.store', $this->lot), ['category' => 'power', 'amount' => '45,000', 'spent_on' => '2026-10-09'])->assertSessionHasErrors('spent_on');
    $this->actingAs($this->owner)->post(route('dealer.books.expenses.store', $this->lot), ['category' => 'power', 'amount' => '1500.50', 'spent_on' => '2026-10-04'])->assertSessionHasErrors('amount');

    $this->actingAs($this->owner)->get(route('dealer.books.expenses.index', $this->lot))
        ->assertInertia(fn (Assert $page) => $page->component('Dealer/Books/Expenses')->where('total', '₦345,000')->has('expenses.data', 2));

    $rent = LotExpense::withoutGlobalScopes()->where('category', 'rent')->sole();
    Storage::disk('local')->assertExists($rent->receipt_path);
    $this->actingAs($this->owner)->get(route('dealer.books.expenses.receipt', [$this->lot, $rent]))->assertOk();

    $this->actingAs($this->owner)->get(route('dealer.manager.reports', [$this->lot, 'type' => 'expenses', 'period' => '30d']))
        ->assertInertia(fn (Assert $page) => $page->where('report.rows.0.category', 'Rent')->where('report.rows.0.amount', 300_000)->where('report.totals.amount', 345_000));

    $this->actingAs($this->owner)->delete(route('dealer.books.expenses.destroy', [$this->lot, $rent]))->assertSessionHasNoErrors();
    Storage::disk('local')->assertMissing($rent->receipt_path);
    expect(LotExpense::withoutGlobalScopes()->count())->toBe(1);
});

it('works out staff and agent commissions on delivery and shows them in profit and loss', function () {
    // Only the owner sets staff commission: 1% of the sale price for the sales rep.
    $this->actingAs($this->manager)->put(route('dealer.books.commissions.rule', $this->lot), ['member' => ($this->member)($this->sales)->id, 'type' => 'percent_sale', 'value' => '1'])->assertForbidden();
    $this->actingAs($this->owner)->put(route('dealer.books.commissions.rule', $this->lot), ['member' => ($this->member)($this->sales)->id, 'type' => 'percent_sale', 'value' => '1'])->assertSessionHasNoErrors();
    expect(($this->member)($this->sales))->commission_value->toBe(100);

    $this->actingAs($this->owner)->post(route('dealer.vehicles.costs.store', [$this->lot, $this->car]), ['type' => 'purchase', 'amount' => '7,500,000', 'incurred_at' => '2026-09-20']);
    $this->actingAs($this->owner)->post(route('dealer.books.expenses.store', $this->lot), ['category' => 'rent', 'amount' => '300,000', 'spent_on' => '2026-10-03']);

    $order = ($this->sell)();
    $this->actingAs($this->owner)->put(route('dealer.manager.orders.agent', [$this->lot, $order]), ['agent_name' => 'Musa Bello', 'agent_phone' => '08035550177', 'agent_commission' => '50,000'])
        ->assertSessionHasNoErrors();
    expect(Commission::withoutGlobalScopes()->count())->toBe(0); // nothing until the car is delivered

    ($this->deliver)($order);
    $staff = Commission::withoutGlobalScopes()->where('payee_type', 'staff')->sole();
    $agent = Commission::withoutGlobalScopes()->where('payee_type', 'agent')->sole();
    expect($staff)->amount->toBe(9_600_000)->payee_name->toBe('Tunde Bakare')->status->toBe(CommissionStatus::Due)
        ->and($agent)->amount->toBe(5_000_000)->payee_phone->toBe('+2348035550177');

    // Profit on the order: ₦9.6m − ₦7.5m − ₦146,000 commissions.
    $this->actingAs($this->owner)->get(route('dealer.manager.orders.show', [$this->lot, $order]))
        ->assertInertia(fn (Assert $page) => $page->where('profit.commissions', '₦146,000')->where('profit.profit', '₦1,954,000')->has('agent.commissions', 2));

    $this->actingAs($this->owner)->get(route('dealer.manager.reports', [$this->lot, 'type' => 'profit-loss', 'period' => '30d']))
        ->assertInertia(fn (Assert $page) => $page->where('report.rows.0.revenue', 9_600_000)->where('report.rows.0.costs', 7_500_000)
            ->where('report.rows.0.commissions', 146_000)->where('report.rows.0.gross', 1_954_000)->where('report.rows.0.expenses', 300_000)->where('report.rows.0.net', 1_654_000));

    $this->actingAs($this->owner)->get(route('dealer.books.commissions.index', $this->lot))
        ->assertInertia(fn (Assert $page) => $page->component('Dealer/Books/Commissions')->where('totalDue', '₦146,000')->has('commissions.data', 2)->where('canSetRules', true));

    $this->actingAs($this->manager)->post(route('dealer.books.commissions.pay', [$this->lot, $agent]), ['method' => 'cash'])->assertSessionHasNoErrors();
    expect($agent->refresh())->status->toBe(CommissionStatus::Paid)
        ->and(AuditLog::where('action', 'commission.paid')->count())->toBe(1);

    // A paid commission never changes; changing the agent afterwards leaves it alone.
    $this->actingAs($this->owner)->put(route('dealer.manager.orders.agent', [$this->lot, $order]), ['agent_name' => 'Musa Bello', 'agent_commission' => '80,000']);
    expect($agent->refresh()->amount)->toBe(5_000_000);
});

it('pays a share of the profit when that is the rule', function () {
    $this->actingAs($this->owner)->put(route('dealer.books.commissions.rule', $this->lot), ['member' => ($this->member)($this->sales)->id, 'type' => 'percent_profit', 'value' => '10'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(route('dealer.vehicles.costs.store', [$this->lot, $this->car]), ['type' => 'purchase', 'amount' => '7,600,000', 'incurred_at' => '2026-09-20']);

    ($this->deliver)(($this->sell)());

    // 10% of ₦2m profit.
    expect(Commission::withoutGlobalScopes()->sole()->amount)->toBe(20_000_000);
});

it('sells a car for its owner and settles the payout on delivery', function () {
    $this->actingAs($this->owner)->post(route('dealer.vehicles.consignment.store', [$this->lot, $this->car]), [
        'owner_name' => 'Chidi Okeke', 'owner_phone' => '08035550133', 'deal' => 'fixed', 'owner_amount' => '8,000,000', 'agreed_on' => '2026-10-01',
    ])->assertSessionHasNoErrors();
    $consignment = Consignment::withoutGlobalScopes()->sole();
    expect($consignment)->status->toBe(ConsignmentStatus::Active)->owner_amount->toBe(800_000_000);

    // Only one at a time per car.
    $this->actingAs($this->owner)->post(route('dealer.vehicles.consignment.store', [$this->lot, $this->car]), [
        'owner_name' => 'Chidi Okeke', 'deal' => 'fixed', 'owner_amount' => '8,000,000', 'agreed_on' => '2026-10-01',
    ])->assertSessionHasErrors('owner_name');

    // The seller's own spend on the car counts too.
    $this->actingAs($this->owner)->post(route('dealer.vehicles.costs.store', [$this->lot, $this->car]), ['type' => 'cleaning', 'amount' => '50,000', 'incurred_at' => '2026-10-02']);
    $this->actingAs($this->owner)->get(route('dealer.vehicles.costs.index', [$this->lot, $this->car]))
        ->assertInertia(fn (Assert $page) => $page->where('consignment.owner', 'Chidi Okeke')->where('consignable', false)->where('profit.costs', '₦8,050,000')->where('profit.profit', '₦1,950,000'));

    $order = ($this->sell)();
    ($this->deliver)($order);

    expect($consignment->refresh())->status->toBe(ConsignmentStatus::Sold)->sale_amount->toBe(960_000_000)->payout_amount->toBe(800_000_000);
    $this->actingAs($this->owner)->get(route('dealer.manager.orders.show', [$this->lot, $order]))
        ->assertInertia(fn (Assert $page) => $page->where('profit.costs', '₦8,050,000')->where('profit.profit', '₦1,550,000'));
    $this->actingAs($this->owner)->get(route('dealer.books.consignments.index', [$this->lot, 'tab' => 'sold']))
        ->assertInertia(fn (Assert $page) => $page->component('Dealer/Books/Consignments')->where('owedToOwners', '₦8,000,000')->has('consignments.data', 1));
    $this->actingAs($this->owner)->get(route('dealer.books.consignments.show', [$this->lot, $consignment]))
        ->assertInertia(fn (Assert $page) => $page->component('Dealer/Books/Consignment')->where('consignment.payout', '₦8,000,000')->where('consignment.seller_keeps', '₦1,600,000'));

    $this->actingAs($this->owner)->post(route('dealer.books.consignments.pay', [$this->lot, $consignment]), ['method' => 'transfer', 'reference' => 'TRF/77'])->assertSessionHasNoErrors();
    expect($consignment->refresh())->status->toBe(ConsignmentStatus::PaidOut)->paid_reference->toBe('TRF/77');
});

it('works out a commission deal and gives an unsold car back', function () {
    $this->actingAs($this->owner)->post(route('dealer.vehicles.consignment.store', [$this->lot, $this->car]), [
        'owner_name' => 'Chidi Okeke', 'deal' => 'commission', 'commission_rate' => '10', 'agreed_on' => '2026-10-01',
    ])->assertSessionHasNoErrors();
    $consignment = Consignment::withoutGlobalScopes()->sole();
    expect($consignment->payoutFor(960_000_000))->toBe(864_000_000)
        ->and($consignment->terms())->toBe('Seller keeps 10%');

    // Not while a buyer has an open order.
    $order = ($this->sell)();
    $this->actingAs($this->owner)->post(route('dealer.books.consignments.return', [$this->lot, $consignment]), ['reason' => 'Owner wants it back'])->assertSessionHasErrors('reason');
    $this->actingAs($this->owner)->post(route('dealer.manager.orders.cancel', [$this->lot, $order]), ['reason' => 'Buyer changed mind', 'money' => 'refund', 'refund_method' => 'transfer']);

    $this->actingAs($this->owner)->post(route('dealer.books.consignments.return', [$this->lot, $consignment]), ['reason' => 'Owner wants it back'])->assertSessionHasNoErrors();
    expect($consignment->refresh()->status)->toBe(ConsignmentStatus::Returned)
        ->and($this->car->refresh()->status)->toBe(VehicleStatus::Hidden);
});

it('keeps the books to owners and managers on Pro', function () {
    foreach (['dealer.books.suppliers.index', 'dealer.books.expenses.index', 'dealer.books.commissions.index', 'dealer.books.consignments.index'] as $name) {
        $this->actingAs($this->sales)->get(route($name, $this->lot))->assertForbidden();
        $this->actingAs($this->manager)->get(route($name, $this->lot))->assertOk();
    }
    $this->actingAs($this->sales)->post(route('dealer.books.expenses.store', $this->lot), ['category' => 'rent', 'amount' => '1,000', 'spent_on' => '2026-10-01'])->assertForbidden();
    $this->actingAs($this->sales)->get(route('dealer.manager.reports', [$this->lot, 'type' => 'profit-loss']))->assertForbidden();

    $this->lot->update(['plan_id' => Plan::where('code', 'starter')->value('id')]);
    $this->actingAs($this->owner)->get(route('dealer.books.expenses.index', $this->lot))->assertForbidden();
    $this->actingAs($this->owner)->get(route('dealer.manager.reports', [$this->lot, 'type' => 'profit-loss']))->assertForbidden();
    $this->actingAs($this->owner)->get(route('dealer.manager.reports', [$this->lot, 'type' => 'sales']))
        ->assertInertia(fn (Assert $page) => $page->where('types.1.value', 'profit-loss')->where('types.1.locked', true));
});

it('keeps each seller\'s books inside its own lot', function () {
    $supplier = Supplier::withoutGlobalScopes()->create(['lot_id' => $this->lot->id, 'name' => 'Cotonou Auto', 'kind' => 'importer']);
    $payment = SupplierPayment::withoutGlobalScopes()->create(['lot_id' => $this->lot->id, 'supplier_id' => $supplier->id, 'amount' => 100_000, 'method' => 'cash', 'paid_on' => '2026-10-01']);
    $expense = LotExpense::withoutGlobalScopes()->create(['lot_id' => $this->lot->id, 'category' => 'rent', 'amount' => 100_000, 'spent_on' => '2026-10-01', 'receipt_path' => 'expenses/x.pdf']);
    $order = ($this->sell)();
    $commission = Commission::withoutGlobalScopes()->create(['lot_id' => $this->lot->id, 'sales_order_id' => $order->id, 'payee_type' => 'agent', 'payee_name' => 'Musa', 'amount' => 100_000, 'status' => 'due']);
    $consignment = Consignment::withoutGlobalScopes()->create(['lot_id' => $this->lot->id, 'vehicle_id' => $this->car->id, 'owner_name' => 'Chidi', 'deal' => 'fixed', 'owner_amount' => 100_000, 'agreed_on' => '2026-10-01']);
    $consignment->forceFill(['status' => ConsignmentStatus::Active])->save();

    $otherOwner = User::factory()->staff()->create();
    $other = app(CreateLot::class)->run($otherOwner, ['name' => 'Autoworld', 'phone' => '+2348021112244']);
    $other->update(['plan_id' => Plan::where('code', 'pro')->value('id')]);
    $as = $this->actingAs($otherOwner);

    $as->get(route('dealer.books.suppliers.show', [$other, $supplier]))->assertNotFound();
    $as->put(route('dealer.books.suppliers.update', [$other, $supplier]), ['name' => 'Mine now', 'kind' => 'dealer'])->assertNotFound();
    $as->delete(route('dealer.books.suppliers.destroy', [$other, $supplier]))->assertNotFound();
    $as->post(route('dealer.books.suppliers.payments.store', [$other, $supplier]), ['amount' => '1,000', 'method' => 'cash', 'paid_on' => '2026-10-01'])->assertNotFound();
    $as->post(route('dealer.books.supplier-payments.void', [$other, $payment]), ['reason' => 'mine'])->assertNotFound();
    $as->delete(route('dealer.books.expenses.destroy', [$other, $expense]))->assertNotFound();
    $as->get(route('dealer.books.expenses.receipt', [$other, $expense]))->assertNotFound();
    $as->post(route('dealer.books.commissions.pay', [$other, $commission]), ['method' => 'cash'])->assertNotFound();
    $as->get(route('dealer.books.consignments.show', [$other, $consignment]))->assertNotFound();
    $as->post(route('dealer.books.consignments.return', [$other, $consignment]), ['reason' => 'mine'])->assertNotFound();
    $as->post(route('dealer.books.consignments.pay', [$other, $consignment]), ['method' => 'cash'])->assertNotFound();
    $as->put(route('dealer.manager.orders.agent', [$other, $order]), ['agent_name' => 'Musa'])->assertNotFound();
    $as->post(route('dealer.vehicles.consignment.store', [$other, $this->car]), ['owner_name' => 'Chidi', 'deal' => 'fixed', 'owner_amount' => '1,000', 'agreed_on' => '2026-10-01'])->assertNotFound();
    // Another lot's staff rule can't be set from here.
    $as->put(route('dealer.books.commissions.rule', $other), ['member' => ($this->member)($this->sales)->id, 'type' => 'fixed', 'value' => '1,000'])->assertSessionHasErrors('member');

    foreach (['dealer.books.suppliers.index', 'dealer.books.expenses.index', 'dealer.books.commissions.index', 'dealer.books.consignments.index'] as $name) {
        $as->get(route($name, $this->lot))->assertForbidden();
    }
    $as->get(route('dealer.books.suppliers.index', $other))->assertInertia(fn (Assert $page) => $page->has('suppliers', 0));
    $as->get(route('dealer.books.commissions.index', $other))->assertInertia(fn (Assert $page) => $page->has('commissions.data', 0));

    expect($supplier->refresh()->name)->toBe('Cotonou Auto')
        ->and($payment->refresh()->voided_at)->toBeNull()
        ->and($commission->refresh()->status)->toBe(CommissionStatus::Due);
});
