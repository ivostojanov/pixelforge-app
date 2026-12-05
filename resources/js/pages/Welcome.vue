<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { CircleDollarSign, RefreshCcw, ShieldCheck } from 'lucide-vue-next';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { Button } from '@/components/ui/button';
import { login, register } from '@/routes';
import { create } from '@/routes/generations';

withDefaults(defineProps<{ canRegister: boolean }>(), { canRegister: true });

const points = [
    {
        icon: CircleDollarSign,
        title: 'Know the price first',
        text: 'See the estimate and the maximum before you generate. Pay the exact cost plus 25%, to the nanodollar.',
    },
    {
        icon: ShieldCheck,
        title: 'Failures are free',
        text: 'If an image fails, you are not charged. Your reserved credits come straight back.',
    },
    {
        icon: RefreshCcw,
        title: 'Live status',
        text: 'Watch each image go from queued to processing to done, with clear errors when something goes wrong.',
    },
];
</script>

<template>
    <Head title="Welcome" />

    <div class="flex min-h-screen flex-col bg-background text-foreground">
        <header
            class="mx-auto flex w-full max-w-5xl items-center justify-between p-6"
        >
            <div class="flex items-center gap-2 font-semibold">
                <span
                    class="flex size-8 items-center justify-center rounded-md bg-primary text-primary-foreground"
                >
                    <AppLogoIcon class="size-5 fill-current" />
                </span>
                {{ $page.props.name }}
            </div>
            <nav class="flex gap-2">
                <Button v-if="$page.props.auth.user" as-child>
                    <Link :href="create()">Open the app</Link>
                </Button>
                <template v-else>
                    <Button variant="ghost" as-child
                        ><Link :href="login()">Log in</Link></Button
                    >
                    <Button v-if="canRegister" as-child
                        ><Link :href="register()">Sign up</Link></Button
                    >
                </template>
            </nav>
        </header>

        <main
            class="mx-auto flex w-full max-w-5xl flex-1 flex-col justify-center gap-12 p-6"
        >
            <div class="max-w-2xl space-y-4">
                <h1 class="text-4xl font-semibold tracking-tight sm:text-5xl">
                    Turn prompts into images, with honest pricing.
                </h1>
                <p class="text-lg text-muted-foreground">
                    Write a prompt, pick a size and quality, and generate.
                    Images are made by Pixelforge, and you pay only for what
                    succeeds.
                </p>
                <Button size="lg" as-child>
                    <Link
                        :href="
                            $page.props.auth.user
                                ? create()
                                : canRegister
                                  ? register()
                                  : login()
                        "
                        >Start generating</Link
                    >
                </Button>
            </div>

            <div class="grid gap-4 sm:grid-cols-3">
                <div
                    v-for="point in points"
                    :key="point.title"
                    class="rounded-xl border p-5"
                >
                    <component
                        :is="point.icon"
                        class="mb-3 size-5 text-primary"
                    />
                    <h2 class="font-medium">{{ point.title }}</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ point.text }}
                    </p>
                </div>
            </div>
        </main>
    </div>
</template>
