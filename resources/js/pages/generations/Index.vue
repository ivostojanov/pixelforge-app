<script setup lang="ts">
import { Head, Link, usePage, usePoll } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CheckCircle2,
    Clock,
    ImageOff,
    Loader2,
    Sparkles,
    XCircle,
} from 'lucide-vue-next';
import { computed, watch } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { cn } from '@/lib/utils';
import { create, index } from '@/routes/generations';
import type {
    BreadcrumbItem,
    Generation,
    GenerationStatus,
    Paginated,
} from '@/types';

const props = defineProps<{ generations: Paginated<Generation> }>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'History', href: index() }];
const page = usePage();

// Refresh while anything on screen is still in flight; stop once all are final.
const inFlight = computed(() =>
    props.generations.data.some((g) => !g.is_final),
);
const { start, stop } = usePoll(
    2000,
    { only: ['generations', 'auth'] },
    { autoStart: false },
);

watch(inFlight, (active) => (active ? start() : stop()), { immediate: true });

const statusMeta: Record<
    GenerationStatus,
    { label: string; icon: typeof Clock; class: string; spin?: boolean }
> = {
    pending: {
        label: 'Submitting',
        icon: Loader2,
        class: 'bg-muted text-muted-foreground',
        spin: true,
    },
    queued: {
        label: 'Queued',
        icon: Clock,
        class: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
    },
    processing: {
        label: 'Processing',
        icon: Loader2,
        class: 'bg-blue-100 text-blue-900 dark:bg-blue-950 dark:text-blue-200',
        spin: true,
    },
    succeeded: {
        label: 'Succeeded',
        icon: CheckCircle2,
        class: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200',
    },
    failed: {
        label: 'Failed',
        icon: XCircle,
        class: 'bg-red-100 text-red-900 dark:bg-red-950 dark:text-red-200',
    },
};

function aspect(size: string): string {
    const [w, h] = size.split('x').map(Number);

    return `${w} / ${h}`;
}

const dateFormat = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});
const number = new Intl.NumberFormat();
</script>

<template>
    <Head title="History" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-xl font-semibold">Your generations</h1>
                    <p class="text-sm text-muted-foreground">
                        Updates live. You pay the actual price once an image
                        succeeds; failures are free.
                    </p>
                </div>
                <Button as-child>
                    <Link :href="create()"><Sparkles /> New generation</Link>
                </Button>
            </div>

            <Alert v-if="page.props.flash.status">
                <AlertDescription>{{
                    page.props.flash.status
                }}</AlertDescription>
            </Alert>

            <div
                v-if="generations.data.length === 0"
                class="rounded-xl border border-dashed p-12 text-center text-muted-foreground"
            >
                No generations yet.
                <Link
                    :href="create()"
                    class="font-medium text-foreground underline underline-offset-4"
                    >Make your first one.</Link
                >
            </div>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <article
                    v-for="g in generations.data"
                    :key="g.id"
                    class="flex flex-col overflow-hidden rounded-xl border bg-card"
                    :data-status="g.status"
                >
                    <div
                        class="relative bg-muted"
                        :style="{ aspectRatio: aspect(g.size) }"
                    >
                        <a
                            v-if="g.image_url"
                            :href="g.image_url"
                            target="_blank"
                            rel="noopener"
                        >
                            <img
                                :src="g.image_url"
                                :alt="g.prompt"
                                class="absolute inset-0 size-full object-cover"
                                loading="lazy"
                            />
                        </a>
                        <div
                            v-else
                            class="absolute inset-0 flex flex-col items-center justify-center gap-2 p-4 text-center text-sm text-muted-foreground"
                        >
                            <template v-if="g.image_expired">
                                <ImageOff class="size-6" /> Image link expired
                                (Pixelforge keeps them 24 hours)
                            </template>
                            <template v-else-if="g.status === 'failed'">
                                <AlertTriangle
                                    class="size-6 text-destructive"
                                />
                                No image
                            </template>
                            <template v-else>
                                <Loader2 class="size-6 animate-spin" />
                                {{
                                    g.status === 'processing'
                                        ? 'Generating…'
                                        : g.status === 'queued'
                                          ? 'Waiting in Pixelforge’s queue…'
                                          : 'Sending to Pixelforge…'
                                }}
                            </template>
                        </div>
                        <Badge
                            :class="
                                cn(
                                    'absolute top-2 left-2 border-0 shadow-sm',
                                    statusMeta[g.status].class,
                                )
                            "
                            data-test="status"
                        >
                            <component
                                :is="statusMeta[g.status].icon"
                                :class="{
                                    'animate-spin': statusMeta[g.status].spin,
                                }"
                            />
                            {{ statusMeta[g.status].label }}
                        </Badge>
                    </div>

                    <div class="flex flex-1 flex-col gap-3 p-4">
                        <p class="line-clamp-3 text-sm" :title="g.prompt">
                            {{ g.prompt }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{ g.size.replace('x', '×') }} ·
                            <span class="capitalize">{{ g.quality }}</span>
                            <template v-if="g.reference_images.length">
                                · {{ g.reference_images.length }} reference
                                image{{
                                    g.reference_images.length > 1 ? 's' : ''
                                }}</template
                            >
                            · {{ dateFormat.format(new Date(g.created_at)) }}
                        </p>

                        <p
                            v-if="g.retrying"
                            class="text-xs text-amber-700 dark:text-amber-300"
                        >
                            Pixelforge is busy. Retrying automatically (attempt
                            {{ g.submit_attempts }}).
                        </p>

                        <div
                            v-if="g.error"
                            class="rounded-md bg-destructive/10 p-3 text-sm text-destructive"
                            data-test="error"
                        >
                            {{ g.error }}
                        </div>

                        <dl
                            class="mt-auto grid grid-cols-2 gap-x-4 gap-y-1 border-t pt-3 text-sm"
                        >
                            <dt class="text-muted-foreground">Estimated</dt>
                            <dd class="text-right tabular-nums">
                                {{ g.estimated_price }}
                                <span class="text-xs text-muted-foreground"
                                    >(max {{ g.max_price }})</span
                                >
                            </dd>
                            <dt class="text-muted-foreground">Actual</dt>
                            <dd
                                class="text-right font-medium tabular-nums"
                                data-test="actual-price"
                                :title="
                                    g.price_exact
                                        ? `$${g.price_exact}`
                                        : undefined
                                "
                            >
                                <template v-if="g.status === 'failed'"
                                    >Free
                                    <span
                                        class="text-xs font-normal text-muted-foreground"
                                        >(failed)</span
                                    ></template
                                >
                                <template v-else-if="g.price">{{
                                    g.price
                                }}</template>
                                <span
                                    v-else
                                    class="font-normal text-muted-foreground"
                                    >when finished</span
                                >
                            </dd>
                        </dl>

                        <details
                            v-if="g.usage"
                            class="text-xs text-muted-foreground"
                        >
                            <summary class="cursor-pointer select-none">
                                Token usage
                            </summary>
                            <div class="mt-1 grid grid-cols-2 gap-x-4">
                                <span>Prompt text</span
                                ><span class="text-right tabular-nums">{{
                                    number.format(g.usage.input_text)
                                }}</span>
                                <span>Reference images</span
                                ><span class="text-right tabular-nums">{{
                                    number.format(g.usage.input_image)
                                }}</span>
                                <span>Image output</span
                                ><span class="text-right tabular-nums">{{
                                    number.format(g.usage.output)
                                }}</span>
                                <span>Reasoning</span
                                ><span class="text-right tabular-nums">{{
                                    number.format(g.usage.reasoning)
                                }}</span>
                            </div>
                        </details>
                    </div>
                </article>
            </div>

            <nav
                v-if="generations.meta.last_page > 1"
                class="flex items-center justify-between pt-2 text-sm"
            >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!generations.links.prev"
                    as-child
                >
                    <Link
                        v-if="generations.links.prev"
                        :href="generations.links.prev"
                        preserve-scroll
                        >Newer</Link
                    >
                    <span v-else>Newer</span>
                </Button>
                <span class="text-muted-foreground"
                    >Page {{ generations.meta.current_page }} of
                    {{ generations.meta.last_page }}</span
                >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!generations.links.next"
                    as-child
                >
                    <Link
                        v-if="generations.links.next"
                        :href="generations.links.next"
                        preserve-scroll
                        >Older</Link
                    >
                    <span v-else>Older</span>
                </Button>
            </nav>
        </div>
    </AppLayout>
</template>
