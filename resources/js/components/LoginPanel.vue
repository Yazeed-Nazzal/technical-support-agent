<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { loginStore } from '@/routes';
import SupportIcon from './SupportIcon.vue';
const form = useForm({ email: '', password: '' });

/** Submit credentials using the server route and clear the password after each attempt. */
function submit(): void {
    form.submit(loginStore(), { onFinish: () => form.reset('password') });
}
</script>

<template>
    <div
        class="mx-auto grid min-h-[75vh] max-w-5xl items-center gap-12 px-2 py-12 lg:grid-cols-2 lg:gap-24"
    >
        <section>
            <div
                class="mb-8 inline-flex size-14 items-center justify-center rounded-xl bg-brand/10 text-brand"
            >
                <SupportIcon name="book" :size="28" />
            </div>
            <p class="eyebrow">Your learning. Our support.</p>
            <h1
                class="mt-4 text-4xl leading-tight font-semibold tracking-tight sm:text-5xl"
            >
                A clearer path<br />to getting help.
            </h1>
            <p class="mt-5 max-w-sm text-base leading-7 text-subtle">
                One place for course questions, payment support, and the people
                who help you move forward.
            </p>
            <div class="mt-9 space-y-5">
                <div
                    v-for="item in [
                        'A dedicated space for every student',
                        'Support requests, always in view',
                        'One shared workspace for your team',
                    ]"
                    :key="item"
                    class="flex items-center gap-3 text-sm"
                >
                    <span
                        class="flex size-6 items-center justify-center rounded-full bg-success/10 text-success-ink"
                        ><SupportIcon name="check" :size="14" /></span
                    >{{ item }}
                </div>
            </div>
        </section>
        <section class="panel p-7 sm:p-10">
            <p class="eyebrow">Welcome back</p>
            <h2 class="mt-3 text-2xl font-semibold tracking-tight">
                Sign in to your workspace
            </h2>
            <p class="mt-2 text-sm leading-6 text-subtle">
                For students and support employees.
            </p>
            <form class="mt-7 space-y-5" @submit.prevent="submit">
                <div>
                    <label
                        for="login-email"
                        class="mb-2 block text-sm font-medium"
                        >Email address</label
                    ><input
                        id="login-email"
                        v-model="form.email"
                        name="email"
                        type="email"
                        autocomplete="username"
                        required
                        maxlength="255"
                        placeholder="you@example.com"
                        class="field"
                        :aria-invalid="!!form.errors.email"
                        :aria-describedby="
                            form.errors.email ? 'email-error' : undefined
                        "
                    />
                    <p
                        v-if="form.errors.email"
                        id="email-error"
                        role="alert"
                        class="mt-2 text-sm text-danger-ink"
                    >
                        {{ form.errors.email }}
                    </p>
                </div>
                <div>
                    <label
                        for="login-password"
                        class="mb-2 block text-sm font-medium"
                        >Password</label
                    ><input
                        id="login-password"
                        v-model="form.password"
                        name="password"
                        type="password"
                        autocomplete="current-password"
                        required
                        placeholder="Enter your password"
                        class="field"
                        :aria-invalid="!!form.errors.password"
                        :aria-describedby="
                            form.errors.password ? 'password-error' : undefined
                        "
                    />
                    <p
                        v-if="form.errors.password"
                        id="password-error"
                        role="alert"
                        class="mt-2 text-sm text-danger-ink"
                    >
                        {{ form.errors.password }}
                    </p>
                </div>
                <button
                    type="submit"
                    :disabled="form.processing"
                    class="button-primary w-full"
                >
                    {{ form.processing ? 'Signing in…' : 'Sign in' }}
                    <SupportIcon name="arrow" :size="16" />
                </button>
            </form>
        </section>
    </div>
</template>
