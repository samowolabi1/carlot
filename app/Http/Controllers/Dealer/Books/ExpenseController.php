<?php

namespace App\Http\Controllers\Dealer\Books;

use App\Domain\LotManager\Actions\RecordExpense;
use App\Domain\LotManager\Enums\ExpenseCategory;
use App\Domain\LotManager\Models\LotExpense;
use App\Domain\LotManager\Support\ManagerReports;
use App\Domain\Lots\Models\Lot;
use App\Domain\Support\Fields;
use App\Domain\Support\Input;
use App\Domain\Support\Money;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The shop's running costs (rent, salaries, diesel…), for the profit and loss report (Pro, owners and managers). */
class ExpenseController extends Controller
{
    public function index(Request $request, Lot $lot): Response
    {
        Gate::authorize('viewCosts', $lot);

        $period = array_key_exists(Input::query($request, 'period'), ManagerReports::PERIODS) ? Input::query($request, 'period') : '30d';
        [$from, $to] = ManagerReports::range($lot, $period);
        $query = ManagerReports::expensesBetween($from->setTimezone($lot->timezone), $to->setTimezone($lot->timezone));
        $total = (int) (clone $query)->sum('amount');
        $expenses = $query->with('creator')->orderByDesc('spent_on')->orderByDesc('id')->paginate(30)->withQueryString();

        return Inertia::render('Dealer/Books/Expenses', [
            'period' => $period,
            'periods' => collect(ManagerReports::PERIODS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'total' => Money::format($total),
            'expenses' => $expenses->through(fn (LotExpense $e) => [
                'ulid' => $e->ulid,
                'category' => $e->category->label(),
                'amount' => $e->money(),
                'date' => $e->spent_on->format('j M Y'),
                'paid_to' => $e->paid_to,
                'note' => $e->note,
                'by' => $e->creator?->name,
                'receipt_url' => $e->receipt_path ? route('dealer.books.expenses.receipt', [$lot, $e]) : null,
            ]),
            'categories' => ExpenseCategory::options(),
            'today' => now($lot->timezone)->toDateString(),
        ])->withViewData(['meta' => ['title' => 'Expenses', 'robots' => 'noindex']]);
    }

    public function store(Request $request, Lot $lot, RecordExpense $record): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $request->merge(['amount' => Fields::cleanMoney($request->input('amount'))]);
        $data = $request->validate([
            'category' => ['required', Rule::enum(ExpenseCategory::class)],
            'amount' => Fields::money(),
            'spent_on' => ['required', 'date', 'before_or_equal:'.now($lot->timezone)->toDateString()],
            'paid_to' => Fields::businessName(required: false),
            'note' => Fields::text(500),
            'receipt' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $record->run($lot, $request->user(), [...$data, 'amount' => Money::fromMajor((int) $data['amount'])], $request->file('receipt'));

        return back()->with('success', 'Expense added.');
    }

    public function destroy(Request $request, Lot $lot, LotExpense $expense, RecordExpense $record): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $record->delete($expense, $request->user());

        return back()->with('success', 'Expense removed.');
    }

    public function receipt(Lot $lot, LotExpense $expense): StreamedResponse
    {
        Gate::authorize('viewCosts', $lot);
        abort_unless($expense->receipt_path !== null && Storage::disk(LotExpense::DISK)->exists($expense->receipt_path), 404);

        return Storage::disk(LotExpense::DISK)->download($expense->receipt_path);
    }
}
