<script setup lang="ts">
import Icon from '@/components/Icon.vue';
import Pager from '@/components/manager/Pager.vue';
import type { ConsignmentRow } from '@/components/manager/types';
import { useShared } from '@/composables/useShared';
import DealerLayout from '@/layouts/DealerLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps<{
    tab: 'active' | 'sold' | 'closed';
    counts: { active: number; sold: number };
    owedToOwners: string;
    consignments: { data: ConsignmentRow[]; links: { url: string | null; label: string; active: boolean }[]; last_page: number };
}>();

const { currentLot } = useShared();
const lot = computed(() => currentLot.value!);

const go = (tab: string) => router.get(route('dealer.books.consignments.index', { lot: lot.value.slug, tab }), {}, { preserveScroll: true });
</script>

<template>
    <Head title="Consignments" />
    <DealerLayout>
        <div>
            <h1 class="text-[30px] font-bold">Consignments</h1>
            <p class="text-[14px] text-muted">Cars you sell for their owners. To add one, open the car's Costs page in Stock and choose "Selling it for its owner".</p>
        </div>

        <section class="card overflow-hidden" aria-labelledby="consignments-heading">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-divider px-4 py-3">
                <h2 id="consignments-heading" class="font-sans text-[16px] font-bold">Owed to owners: {{ owedToOwners }}</h2>
                <div role="tablist" aria-label="Consignments" class="flex gap-1 rounded-xl bg-[#EAE6DE] p-1 max-w-full scroll-row">
                    <button
                        v-for="t in [
                            { value: 'active', label: `On sale (${counts.active})` },
                            { value: 'sold', label: `To pay (${counts.sold})` },
                            { value: 'closed', label: 'Closed' },
                        ]"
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
            <p v-if="consignments.data.length === 0" class="px-4 py-8 text-center text-[15px] text-muted">Nothing here.</p>
            <ul v-else class="divide-y divide-divider">
                <li v-for="c in consignments.data" :key="c.ulid">
                    <Link :href="c.url" class="flex min-h-14 items-center gap-3 px-4 py-3 text-ink no-underline hover:bg-ivory">
                        <span class="flex min-w-0 grow flex-col">
                            <span class="truncate font-semibold">{{ c.car }}</span>
                            <span class="text-[13px] text-muted">{{ c.owner }} · {{ c.terms }}<template v-if="c.sale"> · sold for {{ c.sale }}</template></span>
                        </span>
                        <span class="shrink-0 text-right text-[14px]">
                            <span v-if="c.status === 'sold'" class="font-semibold text-clay-dark">Pay {{ c.payout }}</span>
                            <span v-else class="text-muted">{{ c.status_label }}</span>
                        </span>
                        <Icon name="chevronRight" :size="18" class="shrink-0 text-muted" />
                    </Link>
                </li>
            </ul>
            <Pager :links="consignments.links" :last-page="consignments.last_page" />
        </section>
    </DealerLayout>
</template>
