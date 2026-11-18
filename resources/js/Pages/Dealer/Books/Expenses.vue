<script setup lang="ts">
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import Pager from '@/components/manager/Pager.vue';
import type { Option } from '@/components/manager/types';
import { useShared } from '@/composables/useShared';
import DealerLayout from '@/layouts/DealerLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

type Expense = { ulid: string; category: string; amount: string; date: string; paid_to: string | null; note: string | null; by: string | null; receipt_url: string | null };

const props = defineProps<{
    period: string;
    periods: Option[];
    total: string;
    expenses: { data: Expense[]; links: { url: string | null; label: string; active: boolean }[]; last_page: number; total: number };
    categories: Option[];
    today: string;
}>();

const { currentLot } = useShared();
const lot = computed(() => currentLot.value!);

const form = useForm<{ category: string; amount: string; spent_on: string; paid_to: string; note: string; receipt: File | null }>({
    category: 'rent',
    amount: '',
    spent_on: props.today,
    paid_to: '',
    note: '',
    receipt: null,
});

function add() {
    form.post(route('dealer.books.expenses.store', lot.value.slug), { preserveScroll: true, forceFormData: true, onSuccess: () => form.reset('amount', 'paid_to', 'note', 'receipt') });
}

function remove(e: Expense) {
    if (confirm(`Remove the ${e.category.toLowerCase()} expense of ${e.amount}?`)) {
        router.delete(route('dealer.books.expenses.destroy', [lot.value.slug, e.ulid]), { preserveScroll: true });
    }
}

const go = (period: string) => router.get(route('dealer.books.expenses.index', { lot: lot.value.slug, period }), {}, { preserveScroll: true });
</script>

<template>
    <Head title="Expenses" />
    <DealerLayout>
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-[30px] font-bold">Expenses</h1>
                <p class="text-[14px] text-muted">The shop's running costs: rent, salaries, diesel and the rest. What a car itself cost goes on its Costs page.</p>
            </div>
            <Link :href="route('dealer.manager.reports', { lot: lot.slug, type: 'profit-loss' })" class="btn btn-outline h-11 text-[14px]"><Icon name="chart" :size="18" /> Profit and loss</Link>
        </div>

        <div class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1fr)_380px]">
            <section class="card overflow-hidden" aria-labelledby="expenses-heading">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-divider px-4 py-3">
                    <h2 id="expenses-heading" class="font-sans text-[16px] font-bold">{{ total }} spent</h2>
                    <label class="flex items-center gap-2 text-[14px]">
                        <span class="sr-only">Period</span>
                        <select :value="period" class="field h-11 w-auto" @change="go(($event.target as HTMLSelectElement).value)">
                            <option v-for="p in periods" :key="p.value" :value="p.value">{{ p.label }}</option>
                        </select>
                    </label>
                </div>
                <p v-if="expenses.data.length === 0" class="px-4 py-8 text-center text-[15px] text-muted">No expenses in this period.</p>
                <ul v-else class="divide-y divide-divider">
                    <li v-for="e in expenses.data" :key="e.ulid" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                        <span class="flex min-w-0 grow flex-col">
                            <span class="font-semibold">{{ e.category }} · {{ e.amount }}</span>
                            <span class="text-[13px] text-muted">
                                {{ e.date }}<template v-if="e.paid_to"> · {{ e.paid_to }}</template><template v-if="e.note"> · {{ e.note }}</template><template v-if="e.by"> · {{ e.by }}</template>
                            </span>
                        </span>
                        <span class="flex shrink-0 items-center gap-3">
                            <a v-if="e.receipt_url" :href="e.receipt_url" class="inline-flex h-11 items-center gap-1 text-[14px] font-semibold"><Icon name="download" :size="16" /> Receipt</a>
                            <button type="button" class="h-11 min-w-11 px-1 text-[13px] font-semibold text-muted hover:text-danger" @click="remove(e)">Remove</button>
                        </span>
                    </li>
                </ul>
                <Pager :links="expenses.links" :last-page="expenses.last_page" />
            </section>

            <form class="card flex flex-col gap-3 self-start p-5" @submit.prevent="add">
                <h2 class="font-sans text-[16px] font-bold">Add an expense</h2>
                <label class="field-label">
                    What for
                    <select v-model="form.category" class="field">
                        <option v-for="c in categories" :key="c.value" :value="c.value">{{ c.label }}</option>
                    </select>
                </label>
                <label class="field-label">Amount<input v-field="'money'" v-model="form.amount" class="field" inputmode="numeric" required placeholder="₦0" /><InputError :message="form.errors.amount" /></label>
                <label class="field-label">Date<input v-model="form.spent_on" type="date" :max="today" class="field" required /><InputError :message="form.errors.spent_on" /></label>
                <label class="field-label"><span>Paid to <span class="font-normal text-muted">(optional)</span></span><input v-field="'business_name'" v-model="form.paid_to" class="field" placeholder="e.g. Landlord, IKEDC" /><InputError :message="form.errors.paid_to" /></label>
                <label class="field-label"><span>Note <span class="font-normal text-muted">(optional)</span></span><input v-field="{ kind: 'text', max: 500 }" v-model="form.note" class="field" /></label>
                <div class="field-label">
                    <span>Receipt <span class="font-normal text-muted">(optional)</span></span>
                    <label class="btn btn-outline h-11 cursor-pointer self-start px-4 text-[14px] has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-forest/30">
                        <Icon name="paperclip" :size="16" /> {{ form.receipt ? form.receipt.name : 'Add a photo or PDF' }}
                        <input type="file" accept="image/*,application/pdf" class="sr-only" @change="form.receipt = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                    </label>
                    <InputError :message="form.errors.receipt" />
                </div>
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Add expense</button>
            </form>
        </div>
    </DealerLayout>
</template>
