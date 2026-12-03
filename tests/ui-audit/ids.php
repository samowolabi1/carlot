<?php

// Run with: php artisan tinker --execute "require 'tests/ui-audit/ids.php';"  Writes the demo records the crawler visits.

use App\Domain\Accounts\Models\User;
use App\Domain\Appointments\Models\Appointment;
use App\Domain\Finance\Models\FinanceApplication;
use App\Domain\Helpdesk\Models\SupportTicket;
use App\Domain\Inventory\Enums\VehicleStatus;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\Leads\Models\Lead;
use App\Domain\LotManager\Models\Consignment;
use App\Domain\LotManager\Models\LotCustomer;
use App\Domain\LotManager\Models\SalesOrder;
use App\Domain\LotManager\Models\Supplier;
use App\Domain\LotManager\Support\OrderLinks;
use App\Domain\Lots\Models\Lot;

$lot = Lot::withoutGlobalScopes()->where('name', 'Ade Motors')->firstOrFail();
$ngozi = User::where('email', 'buyer@demo.test')->firstOrFail();
$cars = Vehicle::withoutGlobalScopes()->where('lot_id', $lot->id)->orderBy('id')->get();
$available = $cars->where('status', VehicleStatus::Available)->values();
$lead = Lead::withoutGlobalScopes()->where('lot_id', $lot->id)->where('customer_id', $ngozi->id)->latest('id')->firstOrFail();
$order = SalesOrder::withoutGlobalScopes()->where('lot_id', $lot->id)->latest('id')->firstOrFail();

$ids = [
    'lot' => $lot->slug,
    'lot2' => Lot::withoutGlobalScopes()->where('name', 'Lekki Prestige Autos')->value('slug'),
    'veh' => $cars->first()->ulid,
    'car' => $available->first()->ulid,
    'offerCar' => $available->last()->ulid,
    'reserveCar' => $available->get(1)?->ulid ?? $available->first()->ulid,
    'inspected' => $cars->firstWhere('inspection_id', '!=', null)?->ulid ?? $cars->first()->ulid,
    'lead' => $lead->ulid,
    'conversation' => $lead->conversation()->value('ulid'),
    'booking' => Appointment::withoutGlobalScopes()->where('customer_id', $ngozi->id)->latest('id')->value('ulid'),
    'finance' => FinanceApplication::query()->latest('id')->value('ulid'),
    'ticket' => SupportTicket::withoutGlobalScopes()->where('lot_id', $lot->id)->value('ulid'),
    'customer' => LotCustomer::withoutGlobalScopes()->where('lot_id', $lot->id)->value('ulid'),
    'order' => $order->ulid,
    'track' => str_replace(rtrim((string) config('app.url'), '/'), '', OrderLinks::track($order)),
    'supplier' => Supplier::withoutGlobalScopes()->where('lot_id', $lot->id)->value('ulid'),
    'consignment' => Consignment::withoutGlobalScopes()->where('lot_id', $lot->id)->value('ulid'),
    'lender' => 'kobo-motor-finance',
    'password' => (string) config('lotlink.demo_password'),
    'adminEmail' => (string) config('lotlink.first_admin.email'),
    'adminPassword' => (string) config('lotlink.first_admin.password'),
];

$dir = getenv('AUDIT_DIR') ?: storage_path('ui-audit');
@mkdir($dir, 0775, true);
file_put_contents($dir.'/ids.json', json_encode($ids, JSON_PRETTY_PRINT));
echo json_encode($ids, JSON_PRETTY_PRINT), "\n";
