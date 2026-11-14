<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\LotManager\Models\SalesOrder;
use App\Domain\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;

class SetOrderAgent
{
    public function __construct(private readonly AccrueCommissions $commissions) {}

    /**
     * The outside agent (middleman) who brought the buyer, and what they were promised. On a delivered order
     * the agent's commission is worked out again (unless it was already paid). Empty name removes the agent.
     *
     * @param  array{agent_name?: ?string, agent_phone?: ?string, agent_commission?: ?int}  $data
     */
    public function run(SalesOrder $order, User $user, array $data): SalesOrder
    {
        return DB::transaction(function () use ($order, $user, $data): SalesOrder {
            $locked = SalesOrder::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);
            $name = filled($data['agent_name'] ?? null) ? trim((string) $data['agent_name']) : null;

            $locked->forceFill([
                'agent_name' => $name,
                'agent_phone' => $name ? PhoneNumber::tryNormalize($data['agent_phone'] ?? null) : null,
                'agent_commission' => $name ? (int) ($data['agent_commission'] ?? 0) : 0,
            ])->save();

            AuditLog::record('order.agent', $locked, ['agent' => $name, 'commission' => $locked->agent_commission], $user);
            $this->commissions->run($locked);

            return $locked;
        });
    }
}
