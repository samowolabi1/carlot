<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\LotManager\Enums\CommissionType;
use App\Domain\Lots\Models\LotMember;

class SetCommissionRule
{
    /**
     * A staff member's commission on the cars they sell. `value` is basis points for a percentage (150 = 1.5%)
     * or minor units for a fixed amount. Applies to cars delivered from now on; commissions already worked
     * out keep their amount.
     */
    public function run(LotMember $member, User $user, CommissionType $type, int $value): LotMember
    {
        $before = ['type' => $member->commission_type?->value, 'value' => $member->commission_value];
        $member->forceFill(['commission_type' => $type, 'commission_value' => $type === CommissionType::None ? 0 : $value])->save();

        AuditLog::record('commission.rule', null, ['user_id' => $member->user_id, 'before' => $before, 'after' => ['type' => $type->value, 'value' => $member->commission_value]], $user, $member->lot_id);

        return $member;
    }
}
