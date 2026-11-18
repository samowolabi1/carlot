<script setup lang="ts">
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import type { ConsignmentRow, Option } from '@/components/manager/types';
import { useShared } from '@/composables/useShared';
import DealerLayout from '@/layouts/DealerLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    consignment: ConsignmentRow & {
        note: string | null;
        agreed_on: string;
        return_reason: string | null;
        returned_on: string | null;
        paid_on: string | null;
        paid_method: string | null;
        paid_reference: string | null;
        order_no: string | null;
        order_url: string | null;
        costs_url: string | null;
        list_price: string | null;
        expected_payout: string | null;
        seller_keeps: string | null;
        own_costs: string | null;
    };
    lot: { name: string };
    methods: Option[];
}>();

const { currentLot } = useShared();
const current = computed(() => currentLot.value!);
const c = computed(() => props.consignment);

const pay = useForm({ method: 'transfer', reference: '' });
const back = useForm({ reason: '' });
const returning = ref(false);

const print = () => window.print();

function payOwner() {
    pay.post(route('dealer.books.consignments.pay', [current.value.slug, c.value.ulid]), { preserveScroll: true });
}

function giveBack() {
    back.post(route('dealer.books.consignments.return', [current.value.slug, c.value.ulid]), { preserveScroll: true, onSuccess: () => (returning.value = false) });
}

// A plain statement the seller can send the owner on WhatsApp.
const statement = computed(() => {
    const lines = [`${props.lot.name}: statement for your ${c.value.car}`, `Terms: ${c.value.terms} (agreed ${c.value.agreed_on})`];
    if (c.value.sale) lines.push(`Sold for ${c.value.sale}`, `Your payout: ${c.value.payout}`);
    if (c.value.paid_on) lines.push(`Paid to you on ${c.value.paid_on} by ${c.value.paid_method}${c.value.paid_reference ? ` (${c.value.paid_reference})` : ''}`);
    else if (c.value.status === 'sold') lines.push('Payment to you: pending');
    if (c.value.status === 'active') lines.push(`Status: on sale${c.value.list_price ? ` at ${c.value.list_price}` : ''}`);
    if (c.value.returned_on) lines.push(`Returned to you on ${c.value.returned_on}`);
    return lines.join('\n');
});
const whatsapp = computed(() => (c.value.owner_whatsapp ? `https://wa.me/${c.value.owner_whatsapp}?text=${encodeURIComponent(statement.value)}` : null));
</script>

<template>
    <Head :title="`Consignment · ${consignment.owner}`" />
    <DealerLayout>
        <Link :href="route('dealer.books.consignments.index', current.slug)" class="inline-flex h-11 items-center gap-1 self-start text-[14px] font-semibold no-underline print:hidden">
            <Icon name="chevronLeft" :size="18" /> Consignments
        </Link>
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <p class="text-[14px] font-semibold text-muted">Owner's statement · {{ consignment.status_label }}</p>
                <h1 class="text-[28px] font-bold">{{ consignment.car }}</h1>
                <p class="text-[14px] text-muted">{{ consignment.owner }}<template v-if="consignment.owner_phone"> · {{ consignment.owner_phone }}</template></p>
            </div>
            <div class="flex flex-wrap gap-2 print:hidden">
                <a v-if="whatsapp" :href="whatsapp" target="_blank" rel="noopener" class="btn btn-outline h-11 text-[14px]"><Icon name="whatsapp" :size="18" /> Send statement</a>
                <button type="button" class="btn btn-outline h-11 text-[14px]" @click="print"><Icon name="download" :size="18" /> Print</button>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1fr)_380px]">
            <section class="card p-5" aria-labelledby="statement-heading">
                <h2 id="statement-heading" class="mb-3 font-sans text-[16px] font-bold">Statement</h2>
                <dl class="flex flex-col gap-2 text-[14px]">
                    <div class="flex justify-between gap-4"><dt class="text-muted">Agreed</dt><dd class="text-right">{{ consignment.terms }} · {{ consignment.agreed_on }}</dd></div>
                    <div v-if="consignment.list_price && consignment.status === 'active'" class="flex justify-between gap-4"><dt class="text-muted">On sale at</dt><dd>{{ consignment.list_price }}</dd></div>
                    <div v-if="consignment.expected_payout" class="flex justify-between gap-4"><dt class="text-muted">Owner would get at that price</dt><dd>{{ consignment.expected_payout }}</dd></div>
                    <div v-if="consignment.sale" class="flex justify-between gap-4">
                        <dt class="text-muted">Sold for</dt>
                        <dd><Link v-if="consignment.order_url" :href="consignment.order_url">{{ consignment.sale }} · {{ consignment.order_no }}</Link><template v-else>{{ consignment.sale }}</template></dd>
                    </div>
                    <div v-if="consignment.payout" class="flex justify-between gap-4 border-t border-divider pt-2 font-semibold"><dt>Owner gets</dt><dd>{{ consignment.payout }}</dd></div>
                    <div v-if="consignment.seller_keeps" class="flex justify-between gap-4"><dt class="text-muted">You keep (before your own costs)</dt><dd>{{ consignment.seller_keeps }}</dd></div>
                    <div v-if="consignment.own_costs" class="flex justify-between gap-4"><dt class="text-muted">Your costs on the car</dt><dd><Link v-if="consignment.costs_url" :href="consignment.costs_url">{{ consignment.own_costs }}</Link></dd></div>
                    <div v-if="consignment.paid_on" class="flex justify-between gap-4"><dt class="text-muted">Owner paid</dt><dd class="text-right">{{ consignment.paid_on }} · {{ consignment.paid_method }}<template v-if="consignment.paid_reference"> · {{ consignment.paid_reference }}</template></dd></div>
                    <div v-if="consignment.returned_on" class="flex justify-between gap-4"><dt class="text-muted">Returned to owner</dt><dd class="text-right">{{ consignment.returned_on }} · {{ consignment.return_reason }}</dd></div>
                </dl>
                <p v-if="consignment.note" class="mt-3 text-[14px] text-muted">{{ consignment.note }}</p>
                <p v-if="consignment.status === 'active'" class="mt-3 text-[13px] text-muted">When you deliver this car on a Sales Manager order, the owner's payout is worked out from the sale price.</p>
            </section>

            <div class="flex flex-col gap-5 self-start print:hidden">
                <form v-if="consignment.status === 'sold'" class="card flex flex-col gap-3 p-5" @submit.prevent="payOwner">
                    <h2 class="font-sans text-[16px] font-bold">Pay the owner {{ consignment.payout }}</h2>
                    <fieldset>
                        <legend class="mb-1.5 text-[13px] font-semibold">Method</legend>
                        <div class="grid grid-cols-2 gap-1.5">
                            <label v-for="m in methods" :key="m.value" class="flex h-11 cursor-pointer items-center justify-center rounded-xl border border-line-strong text-[14px] has-[:checked]:border-forest has-[:checked]:bg-forest has-[:checked]:font-semibold has-[:checked]:text-white">
                                <input v-model="pay.method" type="radio" name="method" :value="m.value" class="sr-only" />{{ m.label }}
                            </label>
                        </div>
                        <InputError :message="pay.errors.method" />
                    </fieldset>
                    <label class="field-label"><span>Reference <span class="font-normal text-muted">(optional)</span></span><input v-field="'reference'" v-model="pay.reference" class="field" /></label>
                    <button type="submit" class="btn btn-primary" :disabled="pay.processing">Mark owner paid</button>
                </form>

                <section v-if="consignment.status === 'active'" class="card flex flex-col gap-3 p-5">
                    <h2 class="font-sans text-[16px] font-bold">Owner taking the car back?</h2>
                    <p class="text-[14px] text-muted">The car comes off sale. Its costs and history stay in your books.</p>
                    <button v-if="!returning" type="button" class="btn btn-outline" @click="returning = true">Return to owner</button>
                    <form v-else class="flex flex-col gap-3" @submit.prevent="giveBack">
                        <label class="field-label">Why<input v-field="{ kind: 'text', max: 200 }" v-model="back.reason" class="field" required placeholder="e.g. Owner decided to keep it" /><InputError :message="back.errors.reason" /></label>
                        <button type="submit" class="btn btn-primary" :disabled="back.processing">Return to owner</button>
                    </form>
                </section>
            </div>
        </div>
    </DealerLayout>
</template>
