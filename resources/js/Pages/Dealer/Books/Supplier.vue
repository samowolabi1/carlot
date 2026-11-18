<script setup lang="ts">
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import type { Option } from '@/components/manager/types';
import { useShared } from '@/composables/useShared';
import DealerLayout from '@/layouts/DealerLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Purchase = { ulid: string; car: string; costs_url: string | null; type: string; amount: string; owed: string | null; date: string };
type Payment = { ulid: string; amount: string; method: string; reference: string | null; note: string | null; date: string; by: string | null; voided: boolean; void_reason: string | null };

const props = defineProps<{
    supplier: { ulid: string; name: string; kind: string; kind_label: string; phone: string | null; note: string | null; owed: number; owed_label: string; removable: boolean };
    purchases: Purchase[];
    payments: Payment[];
    kinds: Option[];
    methods: Option[];
}>();

const { currentLot } = useShared();
const lot = computed(() => currentLot.value!);
const today = new Date().toISOString().slice(0, 10);
const editing = ref(false);

const pay = useForm({ amount: props.supplier.owed > 0 ? props.supplier.owed_label : '', method: 'transfer', paid_on: today, reference: '', note: '' });
const edit = useForm({ name: props.supplier.name, phone: props.supplier.phone ?? '', kind: props.supplier.kind, note: props.supplier.note ?? '' });

function recordPayment() {
    pay.post(route('dealer.books.suppliers.payments.store', [lot.value.slug, props.supplier.ulid]), { preserveScroll: true, onSuccess: () => pay.reset('amount', 'reference', 'note') });
}

function save() {
    edit.put(route('dealer.books.suppliers.update', [lot.value.slug, props.supplier.ulid]), { preserveScroll: true, onSuccess: () => (editing.value = false) });
}

function voidPayment(p: Payment) {
    const reason = prompt(`Why void the payment of ${p.amount}?`);
    if (reason) {
        router.post(route('dealer.books.supplier-payments.void', [lot.value.slug, p.ulid]), { reason }, { preserveScroll: true });
    }
}

function remove() {
    if (confirm(`Remove ${props.supplier.name}?`)) {
        router.delete(route('dealer.books.suppliers.destroy', [lot.value.slug, props.supplier.ulid]));
    }
}
</script>

<template>
    <Head :title="supplier.name" />
    <DealerLayout>
        <Link :href="route('dealer.books.suppliers.index', lot.slug)" class="inline-flex h-11 items-center gap-1 self-start text-[14px] font-semibold no-underline">
            <Icon name="chevronLeft" :size="18" /> Suppliers
        </Link>
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <p class="text-[14px] font-semibold text-muted">{{ supplier.kind_label }}<template v-if="supplier.phone"> · {{ supplier.phone }}</template></p>
                <h1 class="text-[28px] font-bold">{{ supplier.name }}</h1>
                <p v-if="supplier.note" class="text-[14px] text-muted">{{ supplier.note }}</p>
            </div>
            <div class="flex gap-2">
                <button type="button" class="btn btn-outline h-11 text-[14px]" @click="editing = !editing">Edit</button>
                <button v-if="supplier.removable" type="button" class="btn btn-outline h-11 text-[14px]" @click="remove">Remove</button>
            </div>
        </div>

        <form v-if="editing" class="card grid gap-3 p-5 sm:grid-cols-2" @submit.prevent="save">
            <label class="field-label">Name<input v-field="'business_name'" v-model="edit.name" class="field" required /><InputError :message="edit.errors.name" /></label>
            <label class="field-label">
                Type
                <select v-model="edit.kind" class="field">
                    <option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option>
                </select>
            </label>
            <label class="field-label"><span>Phone <span class="font-normal text-muted">(optional)</span></span><input v-field="'phone'" v-model="edit.phone" class="field" type="tel" /><InputError :message="edit.errors.phone" /></label>
            <label class="field-label"><span>Note <span class="font-normal text-muted">(optional)</span></span><input v-field="{ kind: 'text', max: 500 }" v-model="edit.note" class="field" /></label>
            <div class="sm:col-span-2"><button type="submit" class="btn btn-primary" :disabled="edit.processing">Save</button></div>
        </form>

        <div class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1fr)_380px]">
            <div class="flex flex-col gap-5">
                <section class="card flex flex-wrap items-center justify-between gap-3 p-5" aria-label="Balance">
                    <span class="flex flex-col">
                        <span class="text-[13px] text-muted">{{ supplier.owed > 0 ? 'You owe them' : supplier.owed < 0 ? 'You have paid ahead' : 'Balance' }}</span>
                        <span class="font-display text-[26px] font-bold" :class="supplier.owed > 0 ? 'text-clay-dark' : 'text-success'">{{ supplier.owed === 0 ? 'Settled' : supplier.owed_label }}</span>
                    </span>
                    <span class="text-[13px] text-muted">Purchases record what was still owed; payments bring it down.</span>
                </section>

                <section class="card overflow-hidden" aria-labelledby="purchases-heading">
                    <h2 id="purchases-heading" class="border-b border-divider px-4 py-3 font-sans text-[16px] font-bold">Purchases</h2>
                    <p v-if="purchases.length === 0" class="px-4 py-6 text-[14px] text-muted">Nothing yet. On a car's Costs page, pick this supplier when you add what you paid.</p>
                    <ul v-else class="divide-y divide-divider">
                        <li v-for="c in purchases" :key="c.ulid" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                            <span class="flex min-w-0 grow flex-col">
                                <Link v-if="c.costs_url" :href="c.costs_url" class="inline-flex min-h-11 min-w-11 items-center self-start font-semibold">{{ c.car }}</Link>
                                <span v-else class="font-semibold">{{ c.car }}</span>
                                <span class="text-[13px] text-muted">{{ c.type }} · {{ c.date }}</span>
                            </span>
                            <span class="flex shrink-0 flex-col text-right text-[14px]">
                                <span class="font-semibold">{{ c.amount }}</span>
                                <span v-if="c.owed" class="text-[13px] text-clay-dark">{{ c.owed }} owed at the time</span>
                            </span>
                        </li>
                    </ul>
                </section>

                <section class="card overflow-hidden" aria-labelledby="payments-heading">
                    <h2 id="payments-heading" class="border-b border-divider px-4 py-3 font-sans text-[16px] font-bold">Payments to them</h2>
                    <p v-if="payments.length === 0" class="px-4 py-6 text-[14px] text-muted">No payments recorded.</p>
                    <ul v-else class="divide-y divide-divider">
                        <li v-for="p in payments" :key="p.ulid" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3" :class="{ 'opacity-60': p.voided }">
                            <span class="flex min-w-0 grow flex-col">
                                <span class="font-semibold" :class="{ 'line-through': p.voided }">{{ p.amount }} · {{ p.method }}</span>
                                <span class="text-[13px] text-muted">
                                    {{ p.date }}<template v-if="p.reference"> · {{ p.reference }}</template><template v-if="p.note"> · {{ p.note }}</template><template v-if="p.by"> · {{ p.by }}</template>
                                    <template v-if="p.voided"> · Voided: {{ p.void_reason }}</template>
                                </span>
                            </span>
                            <button v-if="!p.voided" type="button" class="h-11 min-w-11 shrink-0 px-1 text-[13px] font-semibold text-muted hover:text-danger" @click="voidPayment(p)">Void</button>
                        </li>
                    </ul>
                </section>
            </div>

            <form class="card flex flex-col gap-3 self-start p-5" @submit.prevent="recordPayment">
                <h2 class="font-sans text-[16px] font-bold">Record a payment to them</h2>
                <label class="field-label">Amount<input v-field="'money'" v-model="pay.amount" class="field" inputmode="numeric" required placeholder="₦0" /><InputError :message="pay.errors.amount" /></label>
                <fieldset>
                    <legend class="mb-1.5 text-[13px] font-semibold">Method</legend>
                    <div class="grid grid-cols-2 gap-1.5">
                        <label v-for="m in methods" :key="m.value" class="flex h-11 cursor-pointer items-center justify-center rounded-xl border border-line-strong text-[14px] has-[:checked]:border-forest has-[:checked]:bg-forest has-[:checked]:font-semibold has-[:checked]:text-white">
                            <input v-model="pay.method" type="radio" name="method" :value="m.value" class="sr-only" />{{ m.label }}
                        </label>
                    </div>
                    <InputError :message="pay.errors.method" />
                </fieldset>
                <label class="field-label">Date<input v-model="pay.paid_on" type="date" :max="today" class="field" required /><InputError :message="pay.errors.paid_on" /></label>
                <label class="field-label"><span>Reference <span class="font-normal text-muted">(optional)</span></span><input v-field="'reference'" v-model="pay.reference" class="field" /></label>
                <label class="field-label"><span>Note <span class="font-normal text-muted">(optional)</span></span><input v-field="{ kind: 'text', max: 500 }" v-model="pay.note" class="field" /></label>
                <button type="submit" class="btn btn-primary" :disabled="pay.processing">Record payment</button>
            </form>
        </div>
    </DealerLayout>
</template>
