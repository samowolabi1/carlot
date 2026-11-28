<script setup lang="ts">
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import Pager from '@/components/manager/Pager.vue';
import type { Option } from '@/components/manager/types';
import { useShared } from '@/composables/useShared';
import DealerLayout from '@/layouts/DealerLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Row = {
    ulid: string;
    payee: string;
    kind: string;
    phone: string | null;
    amount: string;
    basis: string | null;
    order_no: string | null;
    order_url: string | null;
    car: string | null;
    date: string | null;
    method: string | null;
};
type Staff = { id: number; name: string; role: string; type: string; value: string; label: string | null };

defineProps<{
    tab: 'due' | 'paid';
    totalDue: string;
    commissions: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; last_page: number };
    staff: Staff[];
    types: Option[];
    methods: Option[];
    canSetRules: boolean;
}>();

const { currentLot } = useShared();
const lot = computed(() => currentLot.value!);
const payMethod = ref('transfer');

const editing = ref<number | null>(null);
const rule = useForm({ member: 0, type: 'none', value: '' });

function editRule(s: Staff) {
    editing.value = s.id;
    rule.clearErrors();
    rule.member = s.id;
    rule.type = s.type;
    rule.value = s.value;
}

function saveRule() {
    rule.put(route('dealer.books.commissions.rule', lot.value.slug), { preserveScroll: true, onSuccess: () => (editing.value = null) });
}

function pay(c: Row) {
    if (confirm(`Mark ${c.amount} to ${c.payee} as paid?`)) {
        router.post(route('dealer.books.commissions.pay', [lot.value.slug, c.ulid]), { method: payMethod.value }, { preserveScroll: true });
    }
}

const tabs = [
    { value: 'due', label: 'To pay' },
    { value: 'paid', label: 'Paid' },
];
const go = (tab: string) => router.get(route('dealer.books.commissions.index', { lot: lot.value.slug, tab }), {}, { preserveScroll: true });
const isPercent = computed(() => rule.type === 'percent_sale' || rule.type === 'percent_profit');
</script>

<template>
    <Head title="Commissions" />
    <DealerLayout>
        <div>
            <h1 class="text-[30px] font-bold">Commissions</h1>
            <p class="text-[14px] text-muted">Worked out when a car is delivered: staff by their rule below, agents by what you agreed on the order.</p>
        </div>

        <div class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1fr)_400px]">
            <section class="card overflow-hidden" aria-labelledby="commissions-heading">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-divider px-4 py-3">
                    <h2 id="commissions-heading" class="font-sans text-[16px] font-bold">To pay: {{ totalDue }}</h2>
                    <div role="tablist" aria-label="Commissions" class="flex gap-1 rounded-xl bg-[#EAE6DE] p-1 max-w-full scroll-row">
                        <button
                            v-for="t in tabs"
                            :key="t.value"
                            type="button"
                            role="tab"
                            :aria-selected="tab === t.value"
                            class="h-9 shrink-0 rounded-[9px] px-3.5 text-[13px] whitespace-nowrap tap"
                            :class="tab === t.value ? 'bg-white font-semibold text-ink' : 'font-medium text-muted'"
                            @click="go(t.value)"
                        >
                            {{ t.label }}
                        </button>
                    </div>
                </div>
                <label v-if="tab === 'due' && commissions.data.length" class="flex items-center gap-2 border-b border-divider px-4 py-2 text-[14px]">
                    Paying by
                    <select v-model="payMethod" class="field h-11 w-auto">
                        <option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option>
                    </select>
                </label>
                <p v-if="commissions.data.length === 0" class="px-4 py-8 text-center text-[15px] text-muted">
                    {{ tab === 'due' ? 'Nothing to pay. Commissions appear here when a car is delivered.' : 'No commissions paid yet.' }}
                </p>
                <ul v-else class="divide-y divide-divider">
                    <li v-for="c in commissions.data" :key="c.ulid" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                        <span class="flex min-w-0 grow flex-col">
                            <span class="font-semibold">{{ c.payee }} · {{ c.amount }}</span>
                            <span class="text-[13px] text-muted">
                                {{ c.kind }}<template v-if="c.phone"> · {{ c.phone }}</template> ·
                                <Link v-if="c.order_url" :href="c.order_url">{{ c.order_no }}</Link><template v-if="c.car"> · {{ c.car }}</template>
                                <template v-if="c.basis"> · {{ c.basis }}</template> · {{ c.date }}<template v-if="c.method"> · {{ c.method }}</template>
                            </span>
                        </span>
                        <button v-if="tab === 'due'" type="button" class="btn btn-outline h-11 shrink-0 px-4 text-[14px]" @click="pay(c)"><Icon name="check" :size="16" /> Mark paid</button>
                    </li>
                </ul>
                <Pager :links="commissions.links" :last-page="commissions.last_page" />
            </section>

            <section class="card self-start overflow-hidden" aria-labelledby="rules-heading">
                <div class="border-b border-divider px-4 py-3">
                    <h2 id="rules-heading" class="font-sans text-[16px] font-bold">Staff commission</h2>
                    <p class="text-[13px] text-muted">{{ canSetRules ? 'For cars they sell. Changes apply to cars delivered from now on.' : 'Only the owner can change these.' }}</p>
                </div>
                <ul class="divide-y divide-divider">
                    <li v-for="s in staff" :key="s.id" class="flex flex-col gap-3 px-4 py-3">
                        <div class="flex items-center gap-3">
                            <span class="flex min-w-0 grow flex-col">
                                <span class="truncate font-semibold">{{ s.name }}</span>
                                <span class="text-[13px] text-muted">{{ s.role }} · {{ s.label ?? 'No commission' }}</span>
                            </span>
                            <button v-if="canSetRules && editing !== s.id" type="button" class="h-11 min-w-11 shrink-0 px-1 text-[14px] font-semibold text-forest hover:text-clay" @click="editRule(s)">Change</button>
                        </div>
                        <form v-if="editing === s.id" class="flex flex-col gap-3" @submit.prevent="saveRule">
                            <label class="field-label">
                                Commission
                                <select v-model="rule.type" class="field">
                                    <option v-for="t in types" :key="t.value" :value="t.value">{{ t.label }}</option>
                                </select>
                            </label>
                            <label v-if="isPercent" class="field-label">
                                Percentage
                                <span class="relative flex">
                                    <input v-model="rule.value" type="number" inputmode="decimal" step="0.01" min="0.01" max="50" class="field pr-10" required />
                                    <span class="absolute inset-y-0 right-3 flex items-center text-muted">%</span>
                                </span>
                                <InputError :message="rule.errors.value" />
                            </label>
                            <label v-else-if="rule.type === 'fixed'" class="field-label">
                                Amount per car
                                <input v-field="'money'" v-model="rule.value" class="field" inputmode="numeric" required placeholder="₦0" />
                                <InputError :message="rule.errors.value" />
                            </label>
                            <div class="flex gap-2">
                                <button type="submit" class="btn btn-primary h-11" :disabled="rule.processing">Save</button>
                                <button type="button" class="btn btn-outline h-11" @click="editing = null">Cancel</button>
                            </div>
                        </form>
                    </li>
                </ul>
            </section>
        </div>
    </DealerLayout>
</template>
