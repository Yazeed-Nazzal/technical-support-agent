<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import LoginPanel from '@/components/LoginPanel.vue';
import SupportIcon from '@/components/SupportIcon.vue';
</script>
<template>
    <div class="min-h-screen bg-canvas px-5 py-6 text-ink sm:px-10">
        <Head title="Sign in" />
        <header class="mx-auto flex max-w-6xl items-center gap-3">
            <span
                class="flex size-10 items-center justify-center rounded-xl bg-brand text-surface"
                ><SupportIcon name="book"
            /></span>
            <p class="font-semibold">
                Learnwell <span class="font-normal text-subtle">/ Support</span>
            </p>
        </header>
        <main><LoginPanel /></main>
    </div>
</template>
