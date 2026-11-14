<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\LotManager\Enums\SupplierKind;
use App\Domain\LotManager\Models\Supplier;
use App\Domain\Lots\Models\Lot;
use App\Domain\Support\PhoneNumber;
use Illuminate\Validation\ValidationException;

class SaveSupplier
{
    /**
     * Add a supplier, or change one's details.
     *
     * @param  array{name: string, phone?: ?string, kind: string, note?: ?string}  $data
     */
    public function run(Lot $lot, User $user, array $data, ?Supplier $supplier = null): Supplier
    {
        $supplier ??= new Supplier(['lot_id' => $lot->id]);
        $supplier->fill([
            'name' => trim($data['name']),
            'phone' => PhoneNumber::tryNormalize($data['phone'] ?? null),
            'kind' => SupplierKind::from($data['kind']),
            'note' => $data['note'] ?? null,
        ]);
        $created = ! $supplier->exists;
        $supplier->save();

        AuditLog::record($created ? 'supplier.added' : 'supplier.updated', $supplier, ['name' => $supplier->name], $user, $lot->id);

        return $supplier;
    }

    /** Only a supplier with no purchases or payments can be removed (the books keep their history). */
    public function delete(Supplier $supplier, User $user): void
    {
        if ($supplier->costs()->exists() || $supplier->payments()->exists()) {
            throw ValidationException::withMessages(['supplier' => 'This supplier has purchases or payments, so it stays in your books.']);
        }

        AuditLog::record('supplier.removed', $supplier, ['name' => $supplier->name], $user, $supplier->lot_id);
        $supplier->delete();
    }
}
