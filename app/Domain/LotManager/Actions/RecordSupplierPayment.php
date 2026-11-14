<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\LotManager\Enums\PaymentMethod;
use App\Domain\LotManager\Models\Supplier;
use App\Domain\LotManager\Models\SupplierPayment;
use Illuminate\Validation\ValidationException;

class RecordSupplierPayment
{
    /**
     * Money paid to a supplier towards what is owed (or ahead of a purchase). Amounts in minor units.
     *
     * @param  array{amount: int, method: string, paid_on: string, reference?: ?string, note?: ?string}  $data
     */
    public function run(Supplier $supplier, User $user, array $data): SupplierPayment
    {
        $payment = SupplierPayment::withoutGlobalScopes()->create([
            'lot_id' => $supplier->lot_id,
            'supplier_id' => $supplier->id,
            'amount' => $data['amount'],
            'currency' => 'NGN',
            'method' => PaymentMethod::from($data['method']),
            'reference' => $data['reference'] ?? null,
            'note' => $data['note'] ?? null,
            'paid_on' => $data['paid_on'],
            'created_by' => $user->id,
        ]);

        AuditLog::record('supplier.payment', $payment, ['supplier' => $supplier->name, 'amount' => $payment->amount, 'method' => $payment->method->value], $user, $supplier->lot_id);

        return $payment;
    }

    /** Payments are never deleted: a mistake is voided with a reason. */
    public function void(SupplierPayment $payment, User $user, string $reason): void
    {
        if ($payment->voided_at !== null) {
            throw ValidationException::withMessages(['reason' => 'This payment was already voided.']);
        }

        $payment->forceFill(['voided_at' => now(), 'void_reason' => $reason])->save();
        AuditLog::record('supplier.payment_voided', $payment, ['amount' => $payment->amount, 'reason' => $reason], $user, $payment->lot_id);
    }
}
