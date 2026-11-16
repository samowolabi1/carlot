<?php

namespace App\Http\Controllers\Dealer\Books;

use App\Domain\LotManager\Actions\SetOrderAgent;
use App\Domain\LotManager\Models\SalesOrder;
use App\Domain\Lots\Models\Lot;
use App\Domain\Support\Fields;
use App\Domain\Support\Money;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** PUT /manager/orders/{order}/agent: the outside agent (middleman) on a sale and their commission (Pro, owners and managers). */
class OrderAgentController extends Controller
{
    public function __invoke(Request $request, Lot $lot, SalesOrder $order, SetOrderAgent $set): RedirectResponse
    {
        Gate::authorize('viewCosts', $lot);
        $request->merge(['agent_commission' => Fields::cleanMoney($request->input('agent_commission'))]);
        $named = filled($request->input('agent_name'));
        $data = $request->validate([
            'agent_name' => Fields::personName(required: false),
            'agent_phone' => Fields::phone(required: false),
            'agent_commission' => $named ? Fields::money(required: false, min: 0) : ['nullable'],
        ]);

        $set->run($order, $request->user(), [...$data, 'agent_commission' => $named ? Money::fromMajor((int) $data['agent_commission']) : 0]);

        return back()->with('success', $named ? 'Agent saved.' : 'Agent removed.');
    }
}
