<script setup lang="ts">
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import type { ConsignmentRow, Option } from '@/components/manager/types';
import { useShared } from '@/composables/useShared';
import DealerLayout from '@/layouts/DealerLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Cost = {
    ulid: string;
    type: string;
    amount: string;
    supplier: string | null;
    supplier_url: string | null;
    owed: string | null;
    note: string | null;
    date: string;
    by: string | null;
    receipt_url: string | null;
};

const props = defineProps<{
    vehicle: { ulid: string; title: string; price: string | null; status: string };
    costs: Cost[];
    total: string;
    profit: { revenue: string; costs: string; commissions: string | null; profit: string; margin: number | null; order_no: string | null; sold: boolean; negative: boolean } | null;
    types: Option[];
    suppliers: Option[];
    consignment: (ConsignmentRow & { payout_label: string; expected: string | null }) | null;
    consignable: boolean;
    deals: Option[];
    today: string;
}>();

const { currentLot } = useShared();
const lot = computed(() => currentLot.value!);
const today = new Date().toISOString().slice(0, 10);

const form = useForm<{ type: string; amount: string; supplier: string; supplier_ulid: string; owed: string; note: string; incurred_at: string; receipt: File | null }>({
    type: props.costs.some((c) => c.type === 'Purchase') ? 'repair' : 'purchase',
    amount: '',
    supplier: '',
    supplier_ulid: '',
    owed: '',
    note: '',
    incurred_at: today,
    receipt: null,
});

function add() {
    form.post(route('dealer.vehicles.costs.store', [lot.value.slug, props.vehicle.ulid]), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => form.reset('amount', 'supplier', 'owed', 'note', 'receipt'),
    });
}

// Selling the car for its owner (consignment).
const consigning = ref(false);
const consign = useForm({ owner_name: '', owner_phone: '', deal: 'fixed', owner_amount: '', commission_rate: '', agreed_on: props.today, note: '' });

function startConsignment() {
    consign.post(route('dealer.vehicles.consignment.store', [lot.value.slug, props.vehicle.ulid]));
}

function remove(c: Cost) {
    if (confirm(`Remove the ${c.type.toLowerCase()} cost of ${c.amount}?`)) {
        router.delete(route('dealer.vehicles.costs.destroy', [lot.value.slug, props.vehicle.ulid, c.ulid]), { preserveScroll: true });
    }
}
</script>

<template>
    <Head :title="`Costs · ${vehicle.title}`" />
    <DealerLayout>
        <Link :href="route('dealer.vehicles.index', lot.slug)" class="inline-flex h-11 items-center gap-1 self-start text-[14px] font-semibold no-underline">
            <Icon name="chevronLeft" :size="18" /> Stock
        </Link>
        <div>
            <p class="text-[14px] font-semibold text-muted">Car costs and profit</p>
            <h1 class="text-[28px] font-bold">{{ vehicle.title }}</h1>
            <p class="text-[14px] text-muted">{{ vehicle.status }}<template v-if="vehicle.price"> · listed at {{ vehicle.price }}</template> · only owners and managers see this page</p>
        </div>

        <div class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1fr)_380px]">
            <div class="flex flex-col gap-5">
                <section v-if="profit" class="card grid gap-4 p-5 sm:grid-cols-3" aria-label="Profit">
                    <div class="flex flex-col">
                        <span class="text-[13px] text-muted">{{ profit.order_no ? (profit.sold ? `Sold on ${profit.order_no}` : `Agreed on ${profit.order_no}`) : 'At the list price' }}</span>
                        <span class="font-display text-[22px] font-bold">{{ profit.revenue }}</span>
                    </div>
                    <div class="flex flex-col">
                        <span class="text-[13px] text-muted">{{ consignment ? "Costs and owner's payout" : 'Costs' }}<template v-if="profit.commissions"> · commissions {{ profit.commissions }}</template></span>
                        <span class="font-display text-[22px] font-bold">{{ profit.costs }}</span>
                    </div>
                    <div class="flex flex-col">
                        <span class="text-[13px] text-muted">{{ profit.negative ? 'Loss' : profit.sold ? 'Profit' : 'Expected profit' }}</span>
                        <span class="font-display text-[22px] font-bold" :class="profit.negative ? 'text-danger' : 'text-success'">
                            {{ profit.negative ? '−' : '' }}{{ profit.profit }}<span v-if="profit.margin !== null" class="text-[14px] font-semibold"> ({{ profit.margin }}%)</span>
                        </span>
                    </div>
                </section>

                <section class="card overflow-hidden" aria-labelledby="costs-heading">
                    <div class="flex items-center justify-between border-b border-divider px-4 py-3">
                        <h2 id="costs-heading" class="font-sans text-[16px] font-bold">Costs</h2>
                        <span class="text-[14px] font-semibold">{{ total }}</span>
                    </div>
                    <p v-if="costs.length === 0" class="px-4 py-6 text-[14px] text-muted">No costs yet. Start with what you paid for the car.</p>
                    <ul v-else class="divide-y divide-divider">
                        <li v-for="c in costs" :key="c.ulid" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                            <span class="flex min-w-0 grow flex-col">
                                <span class="font-semibold">{{ c.type }} · {{ c.amount }}</span>
                                <span class="text-[13px] text-muted">
                                    {{ c.date }}<template v-if="c.supplier">
                                        · <Link v-if="c.supplier_url" :href="c.supplier_url">{{ c.supplier }}</Link><template v-else>{{ c.supplier }}</template></template
                                    ><template v-if="c.owed"> · {{ c.owed }} owed</template><template v-if="c.note"> · {{ c.note }}</template><template v-if="c.by"> · {{ c.by }}</template>
                                </span>
                            </span>
                            <span class="flex shrink-0 items-center gap-3">
                                <a v-if="c.receipt_url" :href="c.receipt_url" class="inline-flex h-11 items-center gap-1 text-[14px] font-semibold"><Icon name="download" :size="16" /> Receipt</a>
                                <button type="button" class="h-11 min-w-11 px-1 text-[13px] font-semibold text-muted hover:text-danger" @click="remove(c)">Remove</button>
                            </span>
                        </li>
                    </ul>
                </section>

                <section v-if="consignment" class="card flex flex-wrap items-center justify-between gap-3 p-5" aria-label="Consignment">
                    <span class="flex flex-col">
                        <span class="text-[13px] text-muted">Selling it for {{ consignment.owner }} · {{ consignment.status_label }}</span>
                        <span class="font-semibold">{{ consignment.terms }}</span>
                        <span v-if="consignment.payout || consignment.expected" class="text-[13px] text-muted">{{ consignment.payout_label }} {{ consignment.payout ?? consignment.expected }}</span>
                    </span>
                    <Link :href="consignment.url" class="btn btn-outline h-11 text-[14px]">Owner's statement</Link>
                </section>
                <section v-else-if="consignable" class="card flex flex-col gap-3 p-5" aria-labelledby="consign-heading">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <span class="flex flex-col">
                            <h2 id="consign-heading" class="font-sans text-[16px] font-bold">Selling it for its owner?</h2>
                            <span class="text-[13px] text-muted">For a car you don't own. Its owner is paid from the sale; you keep the rest.</span>
                        </span>
                        <button v-if="!consigning" type="button" class="btn btn-outline h-11 text-[14px]" @click="consigning = true">It's a consignment</button>
                    </div>
                    <form v-if="consigning" class="grid gap-3 sm:grid-cols-2" @submit.prevent="startConsignment">
                        <label class="field-label">Owner's name<input v-field="'person_name'" v-model="consign.owner_name" class="field" required /><InputError :message="consign.errors.owner_name" /></label>
                        <label class="field-label"><span>Owner's phone <span class="font-normal text-muted">(optional)</span></span><input v-field="'phone'" v-model="consign.owner_phone" class="field" type="tel" /><InputError :message="consign.errors.owner_phone" /></label>
                        <fieldset class="sm:col-span-2">
                            <legend class="mb-1.5 text-[13px] font-semibold">The deal</legend>
                            <div class="grid gap-1.5 sm:grid-cols-2">
                                <label v-for="d in deals" :key="d.value" class="flex min-h-11 cursor-pointer items-center justify-center rounded-xl border border-line-strong px-3 text-center text-[14px] has-[:checked]:border-forest has-[:checked]:bg-forest has-[:checked]:font-semibold has-[:checked]:text-white">
                                    <input v-model="consign.deal" type="radio" name="deal" :value="d.value" class="sr-only" />{{ d.label }}
                                </label>
                            </div>
                        </fieldset>
                        <label v-if="consign.deal === 'fixed'" class="field-label">
                            Owner gets
                            <input v-field="'money'" v-model="consign.owner_amount" class="field" inputmode="numeric" required placeholder="₦0" />
                            <InputError :message="consign.errors.owner_amount" />
                        </label>
                        <label v-else class="field-label">
                            You keep
                            <span class="relative flex">
                                <input v-model="consign.commission_rate" type="number" inputmode="decimal" step="0.01" min="0.01" max="90" class="field pr-10" required />
                                <span class="absolute inset-y-0 right-3 flex items-center text-muted">%</span>
                            </span>
                            <InputError :message="consign.errors.commission_rate" />
                        </label>
                        <label class="field-label">Agreed on<input v-model="consign.agreed_on" type="date" :max="today" class="field" required /><InputError :message="consign.errors.agreed_on" /></label>
                        <label class="field-label sm:col-span-2"><span>Note <span class="font-normal text-muted">(optional)</span></span><input v-field="{ kind: 'text', max: 500 }" v-model="consign.note" class="field" /></label>
                        <div class="flex gap-2 sm:col-span-2">
                            <button type="submit" class="btn btn-primary" :disabled="consign.processing">Save</button>
                            <button type="button" class="btn btn-outline" @click="consigning = false">Cancel</button>
                        </div>
                    </form>
                </section>
            </div>

            <form class="card flex flex-col gap-3 self-start p-5" @submit.prevent="add">
                <h2 class="font-sans text-[16px] font-bold">Add a cost</h2>
                <label class="field-label">
                    What for
                    <select v-model="form.type" class="field">
                        <option v-for="t in types" :key="t.value" :value="t.value">{{ t.label }}</option>
                    </select>
                </label>
                <label class="field-label">Amount<input v-field="'money'" v-model="form.amount" class="field" inputmode="numeric" required placeholder="₦0" /><InputError :message="form.errors.amount" /></label>
                <label class="field-label">Date<input v-model="form.incurred_at" type="date" :max="today" class="field" required /><InputError :message="form.errors.incurred_at" /></label>
                <label v-if="suppliers.length" class="field-label">
                    <span>Supplier <span class="font-normal text-muted">(optional)</span></span>
                    <select v-model="form.supplier_ulid" class="field">
                        <option value="">Not one of my suppliers</option>
                        <option v-for="s in suppliers" :key="s.value" :value="s.value">{{ s.label }}</option>
                    </select>
                    <InputError :message="form.errors.supplier_ulid" />
                </label>
                <label v-if="form.supplier_ulid" class="field-label">
                    <span>Still owed to them <span class="font-normal text-muted">(optional)</span></span>
                    <input v-field="'money'" v-model="form.owed" class="field" inputmode="numeric" placeholder="₦0 if paid in full" />
                    <InputError :message="form.errors.owed" />
                </label>
                <label v-else class="field-label">
                    <span>Paid to <span class="font-normal text-muted">(optional)</span></span>
                    <input v-field="'business_name'" v-model="form.supplier" class="field" placeholder="e.g. Apapa clearing agent" />
                </label>
                <p class="text-[13px] text-muted">
                    Buying on credit? Add the seller in <Link :href="route('dealer.books.suppliers.index', lot.slug)">Suppliers</Link> to track what you owe.
                </p>
                <label class="field-label"><span>Note <span class="font-normal text-muted">(optional)</span></span><input v-field="{ kind: 'text', max: 500 }" v-model="form.note" class="field" /></label>
                <div class="field-label">
                    <span>Receipt <span class="font-normal text-muted">(optional)</span></span>
                    <label class="btn btn-outline h-11 cursor-pointer self-start px-4 text-[14px] has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-forest/30">
                        <Icon name="paperclip" :size="16" /> {{ form.receipt ? form.receipt.name : 'Add a photo or PDF' }}
                        <input type="file" accept="image/*,application/pdf" class="sr-only" @change="form.receipt = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                    </label>
                    <InputError :message="form.errors.receipt" />
                </div>
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Add cost</button>
            </form>
        </div>
    </DealerLayout>
</template>
