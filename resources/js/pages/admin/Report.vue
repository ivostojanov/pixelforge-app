<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { CheckCircle2, ChevronRight, XCircle } from 'lucide-vue-next';
import { reactive, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { report } from '@/routes/admin';
import type { BreadcrumbItem } from '@/types';

type Money = {
    generations: number;
    spend: string;
    cost: string;
    profit: string;
    cost_exact: string;
};
type Day = Money & {
    date: string;
    users: (Money & { user: { id: number; name: string; email: string } })[];
    pixelforge: {
        generations: number;
        cost: string;
        matches: boolean;
        difference: string;
    } | null;
};

const props = defineProps<{
    start: string;
    end: string;
    days: Day[];
    totals: Money & { pixelforge_cost: string | null; matches: boolean | null };
    usage_error: string | null;
    errors?: Record<string, string>;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Admin report', href: report() },
];
const range = reactive({ start: props.start, end: props.end });
const open = ref<Set<string>>(new Set());

function toggle(date: string): void {
    if (open.value.has(date)) {
        open.value.delete(date);
    } else {
        open.value.add(date);
    }
}

function apply(): void {
    router.get(report().url, range, { preserveState: true });
}
</script>

<template>
    <Head title="Admin report" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-6 p-4">
            <div>
                <h1 class="text-xl font-semibold">Spend, cost and profit</h1>
                <p class="text-sm text-muted-foreground">
                    Per UTC day the generation completed (Pixelforge's billing
                    day). Provider cost is checked against
                    <code>GET /v1/usage</code> for this environment's API key.
                </p>
            </div>

            <form
                class="flex flex-wrap items-end gap-3"
                @submit.prevent="apply"
            >
                <div class="grid gap-1">
                    <Label for="start">From (UTC)</Label>
                    <Input id="start" v-model="range.start" type="date" />
                </div>
                <div class="grid gap-1">
                    <Label for="end">To (UTC)</Label>
                    <Input id="end" v-model="range.end" type="date" />
                </div>
                <Button type="submit">Show</Button>
                <InputError :message="errors?.start" class="w-full" />
            </form>

            <Alert v-if="usage_error" variant="destructive">
                <AlertTitle>Pixelforge usage unavailable</AlertTitle>
                <AlertDescription>{{ usage_error }}</AlertDescription>
            </Alert>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-xl border p-4">
                    <div class="text-sm text-muted-foreground">
                        Credit spend
                    </div>
                    <div class="text-2xl font-semibold tabular-nums">
                        {{ totals.spend }}
                    </div>
                    <div class="text-xs text-muted-foreground">
                        {{ totals.generations }} succeeded generations
                    </div>
                </div>
                <div class="rounded-xl border p-4">
                    <div class="text-sm text-muted-foreground">
                        Provider cost
                    </div>
                    <div class="text-2xl font-semibold tabular-nums">
                        {{ totals.cost }}
                    </div>
                    <div class="text-xs text-muted-foreground tabular-nums">
                        ${{ totals.cost_exact }}
                    </div>
                </div>
                <div class="rounded-xl border p-4">
                    <div class="text-sm text-muted-foreground">Profit</div>
                    <div class="text-2xl font-semibold tabular-nums">
                        {{ totals.profit }}
                    </div>
                </div>
                <div class="rounded-xl border p-4">
                    <div class="text-sm text-muted-foreground">
                        Pixelforge says
                    </div>
                    <div
                        class="flex items-center gap-2 text-2xl font-semibold tabular-nums"
                    >
                        {{ totals.pixelforge_cost ?? '—' }}
                        <CheckCircle2
                            v-if="totals.matches === true"
                            class="size-5 text-emerald-600"
                        />
                        <XCircle
                            v-else-if="totals.matches === false"
                            class="size-5 text-destructive"
                        />
                    </div>
                    <div class="text-xs text-muted-foreground">
                        {{
                            totals.matches === true
                                ? 'Matches our records exactly'
                                : totals.matches === false
                                  ? 'Does not match our records'
                                  : 'Not available'
                        }}
                    </div>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th class="p-3 font-medium">Day / user</th>
                            <th class="p-3 text-right font-medium">
                                Generations
                            </th>
                            <th class="p-3 text-right font-medium">
                                Credit spend
                            </th>
                            <th class="p-3 text-right font-medium">
                                Provider cost
                            </th>
                            <th class="p-3 text-right font-medium">Profit</th>
                            <th class="p-3 text-right font-medium">
                                Pixelforge /v1/usage
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="day in days" :key="day.date">
                            <tr
                                class="border-t"
                                :class="{
                                    'cursor-pointer hover:bg-muted/40':
                                        day.users.length,
                                    'text-muted-foreground':
                                        !day.generations &&
                                        !day.pixelforge?.generations,
                                }"
                                @click="day.users.length && toggle(day.date)"
                            >
                                <td class="p-3 font-medium whitespace-nowrap">
                                    <ChevronRight
                                        v-if="day.users.length"
                                        class="inline size-4 transition-transform"
                                        :class="{
                                            'rotate-90': open.has(day.date),
                                        }"
                                    />
                                    {{ day.date }}
                                </td>
                                <td class="p-3 text-right tabular-nums">
                                    {{ day.generations }}
                                </td>
                                <td class="p-3 text-right tabular-nums">
                                    {{ day.spend }}
                                </td>
                                <td
                                    class="p-3 text-right tabular-nums"
                                    :title="`$${day.cost_exact}`"
                                >
                                    {{ day.cost }}
                                </td>
                                <td class="p-3 text-right tabular-nums">
                                    {{ day.profit }}
                                </td>
                                <td
                                    class="p-3 text-right whitespace-nowrap tabular-nums"
                                >
                                    <template v-if="day.pixelforge">
                                        {{ day.pixelforge.cost }} ({{
                                            day.pixelforge.generations
                                        }})
                                        <CheckCircle2
                                            v-if="day.pixelforge.matches"
                                            class="inline size-4 text-emerald-600"
                                            aria-label="matches"
                                        />
                                        <span v-else class="text-destructive">
                                            <XCircle
                                                class="inline size-4"
                                                aria-label="does not match"
                                            />
                                            off by
                                            {{ day.pixelforge.difference }}
                                        </span>
                                    </template>
                                    <span v-else>—</span>
                                </td>
                            </tr>
                            <template v-if="open.has(day.date)">
                                <tr
                                    v-for="row in day.users"
                                    :key="`${day.date}-${row.user.id}`"
                                    class="bg-muted/20 text-muted-foreground"
                                >
                                    <td class="py-2 pr-3 pl-10">
                                        {{ row.user.name }}
                                        <span class="text-xs">{{
                                            row.user.email
                                        }}</span>
                                    </td>
                                    <td class="p-2 text-right tabular-nums">
                                        {{ row.generations }}
                                    </td>
                                    <td class="p-2 text-right tabular-nums">
                                        {{ row.spend }}
                                    </td>
                                    <td class="p-2 text-right tabular-nums">
                                        {{ row.cost }}
                                    </td>
                                    <td class="p-2 text-right tabular-nums">
                                        {{ row.profit }}
                                    </td>
                                    <td />
                                </tr>
                            </template>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
