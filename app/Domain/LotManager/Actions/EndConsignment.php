<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\Inventory\Enums\VehicleStatus;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\Inventory\Support\VehicleStateMachine;
use App\Domain\LotManager\Enums\ConsignmentStatus;
use App\Domain\LotManager\Enums\OrderStatus;
use App\Domain\LotManager\Models\Consignment;
use App\Domain\LotManager\Models\SalesOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EndConsignment
{
    public function __construct(private readonly VehicleStateMachine $states) {}

    /** The car goes back to its owner unsold: it comes off sale (hidden), never deleted. */
    public function run(Consignment $consignment, User $user, string $reason): Consignment
    {
        return DB::transaction(function () use ($consignment, $user, $reason): Consignment {
            $locked = Consignment::withoutGlobalScopes()->lockForUpdate()->findOrFail($consignment->id);

            if ($locked->status !== ConsignmentStatus::Active) {
                throw ValidationException::withMessages(['reason' => 'Only a car still on sale can go back to its owner.']);
            }
            if (SalesOrder::withoutGlobalScopes()->where('vehicle_id', $locked->vehicle_id)->whereIn('status', OrderStatus::open())->exists()) {
                throw ValidationException::withMessages(['reason' => 'This car has an open order. Cancel the order first.']);
            }

            $vehicle = Vehicle::withoutGlobalScopes()->lockForUpdate()->findOrFail($locked->vehicle_id);
            if ($vehicle->status === VehicleStatus::Reserved) {
                throw ValidationException::withMessages(['reason' => 'This car is reserved for a buyer. End the reservation first.']);
            }
            if ($this->states->canTransition($vehicle->status, VehicleStatus::Hidden)) {
                $this->states->transition($vehicle, VehicleStatus::Hidden);
            }

            $locked->forceFill(['status' => ConsignmentStatus::Returned, 'returned_at' => now(), 'return_reason' => $reason])->save();
            AuditLog::record('consignment.returned', $locked, ['reason' => $reason], $user, $locked->lot_id);

            return $locked;
        });
    }
}
