<script setup lang="ts">
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import type { Option } from '@/components/manager/types';
import { useShared } from '@/composables/useShared';
import DealerLayout from '@/layouts/DealerLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Row = { ulid: string; name: string; kind: string; phone: string | null; purchases: number; owed: number; owed_label: string };

defineProps<{ suppliers: Row[]; totalOwed: string; kinds: Option[] }>();

const { currentLot } = useShared();
const lot = computed(() => currentLot.value!);
const adding = ref(false);
const form = useForm({ name: '', phone: '', kind: 'importer', note: '' });

function add() {
    form.post(route('dealer.books.suppliers.store', lot.value.slug), { preserveScroll: true });
}
</script>

<template>
    <Head title="Suppliers" />
    <DealerLayout>
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-[30px] font-bold">Suppliers</h1>
                <p class="text-[14px] text-muted">Who you buy cars and services from, and what you still owe them</p>
            </div>
            <button type="button" class="btn btn-primary h-11 text-[14px]" @click="adding = !adding"><Icon name="plus" :size="18" /> Add supplier</button>
        </div>

        <form v-if="adding" class="card grid gap-3 p-5 sm:grid-cols-2" @submit.prevent="add">
            <label class="field-label">Name<input v-field="'business_name'" v-model="form.name" class="field" required autofocus placeholder="e.g. Cotonou Auto Imports" /><InputError :message="form.errors.name" /></label>
            <label class="field-label">
                Type
                <select v-model="form.kind" class="field">
                    <option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option>
                </select>
            </label>
            <label class="field-label"><span>Phone <span class="font-normal text-muted">(optional)</span></span><input v-field="'phone'" v-model="form.phone" class="field" type="tel" /><InputError :message="form.errors.phone" /></label>
            <label class="field-label"><span>Note <span class="font-normal text-muted">(optional)</span></span><input v-field="{ kind: 'text', max: 500 }" v-model="form.note" class="field" /></label>
            <div class="flex gap-2 sm:col-span-2">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Save supplier</button>
                <button type="button" class="btn btn-outline" @click="adding = false">Cancel</button>
            </div>
        </form>

        <section class="card overflow-hidden" aria-labelledby="suppliers-heading">
            <div class="flex items-center justify-between gap-3 border-b border-divider px-4 py-3">
                <h2 id="suppliers-heading" class="font-sans text-[16px] font-bold">{{ suppliers.length }} {{ suppliers.length === 1 ? 'supplier' : 'suppliers' }}</h2>
                <span class="text-[14px]">You owe <strong>{{ totalOwed }}</strong></span>
            </div>
            <p v-if="suppliers.length === 0" class="px-4 py-8 text-center text-[15px] text-muted">
                No suppliers yet. Add the importers, auctions and dealers you buy from, then pick them when you record what a car cost.
            </p>
            <ul v-else class="divide-y divide-divider">
                <li v-for="s in suppliers" :key="s.ulid">
                    <Link :href="route('dealer.books.suppliers.show', [lot.slug, s.ulid])" class="flex min-h-14 items-center gap-3 px-4 py-3 text-ink no-underline hover:bg-ivory">
                        <span class="flex min-w-0 grow flex-col">
                            <span class="truncate font-semibold">{{ s.name }}</span>
                            <span class="text-[13px] text-muted">{{ s.kind }}<template v-if="s.phone"> · {{ s.phone }}</template> · {{ s.purchases }} {{ s.purchases === 1 ? 'purchase' : 'purchases' }}</span>
                        </span>
                        <span class="shrink-0 text-right text-[14px]">
                            <span v-if="s.owed > 0" class="font-semibold text-clay-dark">Owe {{ s.owed_label }}</span>
                            <span v-else-if="s.owed < 0" class="text-success">Paid ahead {{ s.owed_label }}</span>
                            <span v-else class="text-muted">Settled</span>
                        </span>
                        <Icon name="chevronRight" :size="18" class="shrink-0 text-muted" />
                    </Link>
                </li>
            </ul>
        </section>
    </DealerLayout>
</template>
