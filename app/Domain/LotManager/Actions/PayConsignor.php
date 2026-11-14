<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\LotManager\Enums\ConsignmentStatus;
use App\Domain\LotManager\Enums\PaymentMethod;
use App\Domain\LotManager\Models\Consignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayConsignor
{
    /** Record that the car's owner was paid their share of the sale (audit-logged). */
    public function run(Consignment $consignment, User $user, PaymentMethod $method, ?string $reference = null): Consignment
    {
        return DB::transaction(function () use ($consignment, $user, $method, $reference): Consignment {
            $locked = Consignment::withoutGlobalScopes()->lockForUpdate()->findOrFail($consignment->id);

            if ($locked->status !== ConsignmentStatus::Sold) {
                throw ValidationException::withMessages(['method' => 'The owner is paid once the car is sold and delivered.']);
            }

            $locked->forceFill(['status' => ConsignmentStatus::PaidOut, 'paid_out_at' => now(), 'paid_method' => $method, 'paid_reference' => $reference])->save();
            AuditLog::record('consignment.paid_out', $locked, ['amount' => $locked->payout_amount, 'method' => $method->value], $user, $locked->lot_id);

            return $locked;
        });
    }
}
