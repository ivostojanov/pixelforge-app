<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Coins } from 'lucide-vue-next';
import { ref } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { index, store } from '@/routes/credits';
import type { BreadcrumbItem } from '@/types';

type Transaction = {
    id: number;
    type: 'purchase' | 'hold' | 'release' | 'charge';
    description: string;
    amount: string;
    amount_nano: number;
    prompt: string | null;
    created_at: string;
};

defineProps<{
    packs: { dollars: number; label: string }[];
    transactions: {
        data: Transaction[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Credits', href: index() }];
const page = usePage();
const buying = ref<number | null>(null);

function buy(dollars: number): void {
    buying.value = dollars;
    router.post(
        store().url,
        { dollars },
        { preserveScroll: true, onFinish: () => (buying.value = null) },
    );
}

const dateFormat = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});
</script>

<template>
    <Head title="Credits" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="max-w-3xl space-y-6 p-4">
            <Alert v-if="page.props.flash.status">
                <AlertDescription>{{
                    page.props.flash.status
                }}</AlertDescription>
            </Alert>

            <Card>
                <CardHeader>
                    <CardDescription>Balance</CardDescription>
                    <CardTitle
                        class="text-4xl tabular-nums"
                        data-test="balance"
                        >{{ page.props.auth.credits }}</CardTitle
                    >
                </CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-sm text-muted-foreground">
                        Credits are US dollars. This is a demo: buying is free
                        and no payment is taken.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-for="pack in packs"
                            :key="pack.dollars"
                            :disabled="buying !== null"
                            @click="buy(pack.dollars)"
                        >
                            <Coins /> Buy {{ pack.label }}
                        </Button>
                    </div>
                </CardContent>
            </Card>

            <section class="space-y-2">
                <h2 class="font-semibold">Activity</h2>
                <p class="text-sm text-muted-foreground">
                    When you generate, the maximum price is reserved. When the
                    image is finished the reservation is released and the actual
                    price is charged; failed images are never charged.
                </p>
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-if="transactions.data.length === 0">
                                <td
                                    class="p-4 text-center text-muted-foreground"
                                >
                                    No activity yet.
                                </td>
                            </tr>
                            <tr
                                v-for="t in transactions.data"
                                :key="t.id"
                                class="border-b last:border-0"
                            >
                                <td
                                    class="p-3 whitespace-nowrap text-muted-foreground"
                                >
                                    {{
                                        dateFormat.format(
                                            new Date(t.created_at),
                                        )
                                    }}
                                </td>
                                <td class="p-3">
                                    <div>{{ t.description }}</div>
                                    <div
                                        v-if="t.prompt"
                                        class="line-clamp-1 text-xs text-muted-foreground"
                                    >
                                        {{ t.prompt }}
                                    </div>
                                </td>
                                <td
                                    class="p-3 text-right font-medium whitespace-nowrap tabular-nums"
                                    :class="
                                        t.amount_nano >= 0
                                            ? 'text-emerald-700 dark:text-emerald-400'
                                            : ''
                                    "
                                >
                                    {{ t.amount_nano > 0 ? '+' : ''
                                    }}{{ t.amount }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="flex justify-between">
                    <Link
                        v-if="transactions.prev_page_url"
                        :href="transactions.prev_page_url"
                        class="text-sm underline"
                        >Newer</Link
                    >
                    <span v-else />
                    <Link
                        v-if="transactions.next_page_url"
                        :href="transactions.next_page_url"
                        class="text-sm underline"
                        >Older</Link
                    >
                </div>
            </section>
        </div>
    </AppLayout>
</template>
