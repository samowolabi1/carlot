<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\LotManager\Enums\ExpenseCategory;
use App\Domain\LotManager\Models\LotExpense;
use App\Domain\Lots\Models\Lot;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RecordExpense
{
    /**
     * A running cost of the business. Amounts in minor units; the receipt goes on the private disk.
     *
     * @param  array{category: string, amount: int, spent_on: string, paid_to?: ?string, note?: ?string}  $data
     */
    public function run(Lot $lot, User $user, array $data, ?UploadedFile $receipt = null): LotExpense
    {
        $expense = LotExpense::withoutGlobalScopes()->create([
            'lot_id' => $lot->id,
            'category' => ExpenseCategory::from($data['category']),
            'amount' => $data['amount'],
            'currency' => 'NGN',
            'spent_on' => $data['spent_on'],
            'paid_to' => $data['paid_to'] ?? null,
            'note' => $data['note'] ?? null,
            'receipt_path' => $receipt?->storeAs('expenses/'.$lot->id, Str::lower((string) Str::ulid()).'.'.strtolower($receipt->getClientOriginalExtension() ?: 'pdf'), ['disk' => LotExpense::DISK]) ?: null,
            'created_by' => $user->id,
        ]);

        AuditLog::record('expense.added', $expense, ['category' => $expense->category->value, 'amount' => $expense->amount], $user, $lot->id);

        return $expense;
    }

    public function delete(LotExpense $expense, User $user): void
    {
        AuditLog::record('expense.removed', $expense, ['category' => $expense->category->value, 'amount' => $expense->amount], $user, $expense->lot_id);

        if ($expense->receipt_path) {
            Storage::disk(LotExpense::DISK)->delete($expense->receipt_path);
        }

        $expense->delete();
    }
}
