<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\Inventory\Enums\VehicleStatus;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\LotManager\Enums\ConsignmentDeal;
use App\Domain\LotManager\Enums\ConsignmentStatus;
use App\Domain\LotManager\Models\Consignment;
use App\Domain\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StartConsignment
{
    /**
     * Mark a car as sold on behalf of its owner. Fixed deal: `owner_amount` (minor units) is what the owner gets.
     * Commission deal: `commission_rate` (basis points) is the seller's share of the sale price.
     *
     * @param  array{owner_name: string, owner_phone?: ?string, deal: string, owner_amount?: ?int, commission_rate?: ?int, agreed_on: string, note?: ?string}  $data
     */
    public function run(Vehicle $vehicle, User $user, array $data): Consignment
    {
        return DB::transaction(function () use ($vehicle, $user, $data): Consignment {
            $locked = Vehicle::withoutGlobalScopes()->lockForUpdate()->findOrFail($vehicle->id);

            if ($locked->status === VehicleStatus::Sold) {
                throw ValidationException::withMessages(['owner_name' => 'This car is already sold.']);
            }
            if (Consignment::withoutGlobalScopes()->where('vehicle_id', $locked->id)->where('status', ConsignmentStatus::Active)->exists()) {
                throw ValidationException::withMessages(['owner_name' => 'This car is already on consignment.']);
            }

            $deal = ConsignmentDeal::from($data['deal']);
            $consignment = new Consignment([
                'lot_id' => $locked->lot_id,
                'vehicle_id' => $locked->id,
                'owner_name' => trim($data['owner_name']),
                'owner_phone' => PhoneNumber::tryNormalize($data['owner_phone'] ?? null),
                'deal' => $deal,
                'owner_amount' => $deal === ConsignmentDeal::Fixed ? (int) ($data['owner_amount'] ?? 0) : 0,
                'commission_rate' => $deal === ConsignmentDeal::Commission ? (int) ($data['commission_rate'] ?? 0) : 0,
                'currency' => $locked->currency,
                'agreed_on' => $data['agreed_on'],
                'note' => $data['note'] ?? null,
                'created_by' => $user->id,
            ]);
            $consignment->status = ConsignmentStatus::Active;
            $consignment->save();

            AuditLog::record('consignment.started', $consignment, ['owner' => $consignment->owner_name, 'terms' => $consignment->terms()], $user, $consignment->lot_id);

            return $consignment;
        });
    }
}
