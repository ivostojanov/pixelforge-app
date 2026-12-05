<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { ImagePlus, Info, Loader2, Sparkles, X } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { cn } from '@/lib/utils';
import { index as creditsIndex } from '@/routes/credits';
import { create, estimate, store } from '@/routes/generations';
import type { BreadcrumbItem, Estimate } from '@/types';

const props = defineProps<{
    sizes: string[];
    qualities: string[];
    defaults: { size: string; quality: string };
    maxPromptLength: number;
    maxReferenceImages: number;
    markupPercent: number;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Generate', href: create() }];
const page = usePage();

const form = useForm({
    prompt: '',
    size: props.defaults.size,
    quality: props.defaults.quality,
    reference_images: [] as string[],
});

// Includes keys the server adds beyond the form fields: submission, credits, reference_images.N.
const errors = computed(() => form.errors as Partial<Record<string, string>>);

// Pixelforge counts Unicode characters, not UTF-16 code units.
const promptLength = computed(() => Array.from(form.prompt).length);
const filledReferenceImages = computed(
    () => form.reference_images.filter((url) => url.trim() !== '').length,
);

const sizeLabels: Record<string, string> = {
    '1024x1024': 'Square',
    '1536x1024': 'Landscape',
    '1024x1536': 'Portrait',
};

function sizeBox(size: string): string {
    const [w, h] = size.split('x').map(Number);

    return w > h ? 'h-5 w-7' : w < h ? 'h-7 w-5' : 'h-6 w-6';
}

const quote = ref<Estimate | null>(null);
const quoteError = ref<string | null>(null);
const quoting = ref(false);

async function refreshEstimate(): Promise<void> {
    quoting.value = true;

    try {
        const response = await fetch(
            estimate.url({
                query: {
                    prompt_length: promptLength.value,
                    size: form.size,
                    quality: form.quality,
                    reference_images: filledReferenceImages.value,
                },
            }),
            { headers: { Accept: 'application/json' } },
        );

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        quote.value = await response.json();
        quoteError.value = null;
    } catch {
        quoteError.value = "Couldn't load the price estimate.";
    } finally {
        quoting.value = false;
    }
}

const debouncedEstimate = useDebounceFn(refreshEstimate, 200);

watch(
    () => [
        promptLength.value,
        form.size,
        form.quality,
        filledReferenceImages.value,
    ],
    () => debouncedEstimate(),
);
onMounted(refreshEstimate);

function addReferenceImage(): void {
    if (form.reference_images.length < props.maxReferenceImages) {
        form.reference_images.push('');
    }
}

function removeReferenceImage(index: number): void {
    form.reference_images.splice(index, 1);
}

function submit(): void {
    form.post(store().url, {
        preserveScroll: true,
        onSuccess: () => form.reset('prompt', 'reference_images'),
        onFinish: () => refreshEstimate(),
    });
}

const canSubmit = computed(
    () =>
        form.prompt.trim() !== '' &&
        !form.processing &&
        (quote.value?.can_afford ?? true),
);

const rows = computed(() => {
    const tokens = quote.value?.tokens;

    if (!tokens) {
        return [];
    }

    return [
        {
            label: 'Prompt text',
            note: '≈ 1 per 4 characters, ±15%',
            ...tokens.input_text,
        },
        { label: 'Reference images', note: '765 each', ...tokens.input_image },
        {
            label: 'Image output',
            note: 'exact for size and quality',
            ...tokens.output,
        },
        { label: 'Reasoning', note: 'varies per image', ...tokens.reasoning },
    ];
});

const number = new Intl.NumberFormat();
</script>

<template>
    <Head title="Generate" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid gap-6 p-4 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <form class="space-y-6" @submit.prevent="submit">
                <Alert v-if="errors.submission" variant="destructive">
                    <AlertTitle
                        >Pixelforge didn't accept this generation</AlertTitle
                    >
                    <AlertDescription>{{ errors.submission }}</AlertDescription>
                </Alert>

                <div class="grid gap-2">
                    <div class="flex items-end justify-between">
                        <Label for="prompt">Prompt</Label>
                        <span
                            class="text-xs text-muted-foreground tabular-nums"
                            :class="{
                                'text-destructive':
                                    promptLength > maxPromptLength,
                            }"
                        >
                            {{ number.format(promptLength) }} /
                            {{ number.format(maxPromptLength) }}
                        </span>
                    </div>
                    <textarea
                        id="prompt"
                        v-model="form.prompt"
                        rows="5"
                        required
                        :maxlength="maxPromptLength"
                        placeholder="A lighthouse on a cliff at dawn, oil painting"
                        class="w-full min-w-0 resize-y rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 md:text-sm dark:bg-input/30"
                        @keydown.meta.enter="submit"
                        @keydown.ctrl.enter="submit"
                    />
                    <InputError :message="form.errors.prompt" />
                </div>

                <div class="grid gap-2">
                    <Label>Size</Label>
                    <div
                        class="grid grid-cols-3 gap-2"
                        role="radiogroup"
                        aria-label="Size"
                    >
                        <button
                            v-for="size in sizes"
                            :key="size"
                            type="button"
                            role="radio"
                            :aria-checked="form.size === size"
                            :class="
                                cn(
                                    'flex flex-col items-center gap-2 rounded-lg border p-3 text-sm transition-colors hover:bg-accent',
                                    form.size === size &&
                                        'border-primary bg-accent ring-1 ring-primary',
                                )
                            "
                            @click="form.size = size"
                        >
                            <span class="flex h-8 items-center">
                                <span
                                    :class="
                                        cn(
                                            'rounded-sm border-2 border-current',
                                            sizeBox(size),
                                        )
                                    "
                                />
                            </span>
                            <span class="font-medium">{{
                                sizeLabels[size] ?? size
                            }}</span>
                            <span class="text-xs text-muted-foreground">{{
                                size.replace('x', ' × ')
                            }}</span>
                        </button>
                    </div>
                    <InputError :message="form.errors.size" />
                </div>

                <div class="grid gap-2">
                    <Label>Quality</Label>
                    <div
                        class="inline-flex w-full rounded-lg border p-1"
                        role="radiogroup"
                        aria-label="Quality"
                    >
                        <button
                            v-for="quality in qualities"
                            :key="quality"
                            type="button"
                            role="radio"
                            :aria-checked="form.quality === quality"
                            :class="
                                cn(
                                    'flex-1 rounded-md px-3 py-1.5 text-sm capitalize transition-colors',
                                    form.quality === quality
                                        ? 'bg-primary text-primary-foreground'
                                        : 'hover:bg-accent',
                                )
                            "
                            @click="form.quality = quality"
                        >
                            {{ quality }}
                        </button>
                    </div>
                    <InputError :message="form.errors.quality" />
                </div>

                <div class="grid gap-2">
                    <div class="flex items-center justify-between">
                        <Label
                            >Reference images
                            <span class="font-normal text-muted-foreground"
                                >(optional)</span
                            ></Label
                        >
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="
                                form.reference_images.length >=
                                maxReferenceImages
                            "
                            @click="addReferenceImage"
                        >
                            <ImagePlus /> Add URL
                        </Button>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        Up to {{ maxReferenceImages }} http(s) image URLs to
                        guide the style. Each adds 765 input tokens.
                    </p>
                    <div
                        v-for="(_, i) in form.reference_images"
                        :key="i"
                        class="grid gap-1"
                    >
                        <div class="flex gap-2">
                            <Input
                                v-model="form.reference_images[i]"
                                type="url"
                                inputmode="url"
                                placeholder="https://example.com/style.png"
                                :aria-label="`Reference image ${i + 1}`"
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                :aria-label="`Remove reference image ${i + 1}`"
                                @click="removeReferenceImage(i)"
                            >
                                <X />
                            </Button>
                        </div>
                        <InputError
                            :message="errors[`reference_images.${i}`]"
                        />
                    </div>
                    <InputError :message="form.errors.reference_images" />
                </div>
            </form>

            <aside class="lg:sticky lg:top-4 lg:self-start">
                <Card>
                    <CardHeader>
                        <CardTitle class="flex items-center justify-between">
                            Price
                            <Loader2
                                v-if="quoting"
                                class="size-4 animate-spin text-muted-foreground"
                            />
                        </CardTitle>
                        <CardDescription>
                            Pixelforge's cost plus {{ markupPercent }}%. Failed
                            generations are free.
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <p v-if="quoteError" class="text-sm text-destructive">
                            {{ quoteError }}
                        </p>

                        <template v-if="quote">
                            <div>
                                <div class="text-xs text-muted-foreground">
                                    Estimated
                                </div>
                                <div
                                    class="text-3xl font-semibold tabular-nums"
                                    data-test="estimated-price"
                                >
                                    {{ quote.expected_price }}
                                </div>
                                <div class="text-sm text-muted-foreground">
                                    at most
                                    <span
                                        class="font-medium text-foreground tabular-nums"
                                        data-test="max-price"
                                        >{{ quote.max_price }}</span
                                    >
                                </div>
                            </div>

                            <table class="w-full text-xs">
                                <thead class="text-muted-foreground">
                                    <tr>
                                        <th class="pb-1 text-left font-normal">
                                            Tokens
                                        </th>
                                        <th class="pb-1 text-right font-normal">
                                            expected
                                        </th>
                                        <th class="pb-1 text-right font-normal">
                                            max
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="row in rows"
                                        :key="row.label"
                                        class="border-t"
                                    >
                                        <td class="py-1">
                                            {{ row.label }}
                                            <div
                                                class="text-[11px] text-muted-foreground"
                                            >
                                                {{ row.note }}
                                            </div>
                                        </td>
                                        <td
                                            class="py-1 text-right tabular-nums"
                                        >
                                            {{ number.format(row.expected) }}
                                        </td>
                                        <td
                                            class="py-1 text-right tabular-nums"
                                        >
                                            {{ number.format(row.max) }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>

                            <div
                                class="flex gap-2 rounded-md bg-muted p-3 text-xs text-muted-foreground"
                            >
                                <Info class="mt-0.5 size-3.5 shrink-0" />
                                <span>
                                    The final price depends on the exact token
                                    counts, known once the image is done. We set
                                    aside the maximum from your balance and give
                                    back the difference.
                                </span>
                            </div>

                            <div
                                class="flex items-center justify-between border-t pt-3 text-sm"
                            >
                                <span class="text-muted-foreground"
                                    >Your balance</span
                                >
                                <span class="font-medium tabular-nums">{{
                                    quote.balance
                                }}</span>
                            </div>

                            <Alert
                                v-if="!quote.can_afford || errors.credits"
                                variant="destructive"
                            >
                                <AlertDescription>
                                    {{
                                        errors.credits ??
                                        `This can cost up to ${quote.max_price}, more than your balance.`
                                    }}
                                    <Link
                                        :href="creditsIndex()"
                                        class="font-medium underline underline-offset-4"
                                        >Buy credits</Link
                                    >
                                </AlertDescription>
                            </Alert>
                        </template>

                        <Button
                            class="w-full"
                            size="lg"
                            :disabled="!canSubmit"
                            data-test="generate-button"
                            @click="submit"
                        >
                            <Loader2
                                v-if="form.processing"
                                class="animate-spin"
                            />
                            <Sparkles v-else />
                            Generate
                        </Button>
                        <p class="text-center text-xs text-muted-foreground">
                            {{ page.props.auth.credits }} available · ⌘/Ctrl +
                            Enter to submit
                        </p>
                    </CardContent>
                </Card>
            </aside>
        </div>
    </AppLayout>
</template>
