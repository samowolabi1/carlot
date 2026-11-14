<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\LotManager\Enums\CommissionStatus;
use App\Domain\LotManager\Enums\PaymentMethod;
use App\Domain\LotManager\Models\Commission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayCommission
{
    /** Record that a commission was paid out (audit-logged). */
    public function run(Commission $commission, User $user, PaymentMethod $method): Commission
    {
        return DB::transaction(function () use ($commission, $user, $method): Commission {
            $locked = Commission::withoutGlobalScopes()->lockForUpdate()->findOrFail($commission->id);

            if ($locked->status === CommissionStatus::Paid) {
                throw ValidationException::withMessages(['commission' => 'This commission is already paid.']);
            }

            $locked->forceFill(['status' => CommissionStatus::Paid, 'paid_at' => now(), 'paid_method' => $method, 'paid_by' => $user->id])->save();
            AuditLog::record('commission.paid', $locked, ['payee' => $locked->payee_name, 'amount' => $locked->amount, 'method' => $method->value], $user, $locked->lot_id);

            return $locked;
        });
    }
}
