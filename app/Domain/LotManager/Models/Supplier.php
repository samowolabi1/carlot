<?php

namespace App\Domain\LotManager\Models;

use App\Domain\LotManager\Enums\SupplierKind;
use App\Domain\Lots\Concerns\BelongsToLot;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Someone the seller buys cars or services from (an importer, an auction, another dealer, a clearing agent).
 * What is owed to them = the `owed` part of their car costs − their payments that weren't voided.
 * Owners and managers on Pro only (LotPolicy::viewCosts).
 *
 * @property int $id
 * @property string $ulid
 * @property int $lot_id
 * @property string $name
 * @property string|null $phone
 * @property SupplierKind $kind
 * @property string|null $note
 */
class Supplier extends Model
{
    use BelongsToLot, HasUlids;

    protected $fillable = ['lot_id', 'name', 'phone', 'kind', 'note'];

    protected $hidden = ['id', 'lot_id'];

    protected function casts(): array
    {
        return ['kind' => SupplierKind::class];
    }

    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return HasMany<VehicleCost, $this> */
    public function costs(): HasMany
    {
        return $this->hasMany(VehicleCost::class)->withoutGlobalScope('lot');
    }

    /** @return HasMany<SupplierPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class)->withoutGlobalScope('lot');
    }

    /** Still owed to this supplier, in minor units (negative: paid ahead). */
    public function owed(): int
    {
        return (int) $this->costs()->sum('owed') - (int) $this->payments()->whereNull('voided_at')->sum('amount');
    }
}
