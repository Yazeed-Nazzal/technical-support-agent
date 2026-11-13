<script setup lang="ts">
import { ref } from 'vue';
import SupportIcon from './SupportIcon.vue';

defineProps<{ name: string }>();
const draft = ref('');
const messages = ref<string[]>([]);
const suggestions = [
    'Check my order status',
    'Help with a payment',
    'Course access issue',
];

/** Add a local preview message without calling an AI or saving a conversation. */
function sendMessage(): void {
    if (!draft.value.trim()) return;
    messages.value.push(draft.value.trim());
    draft.value = '';
}
</script>

<template>
    <section
        class="panel flex min-h-[590px] flex-col overflow-hidden"
        aria-label="Agent chat"
    >
        <header
            class="flex items-center gap-3 border-b border-line px-5 py-4 sm:px-7"
        >
            <div
                class="flex size-10 items-center justify-center rounded-xl bg-brand/10 text-brand"
            >
                <SupportIcon name="spark" />
            </div>
            <div class="flex-1">
                <h2 class="text-sm font-semibold">
                    Learning support assistant
                </h2>
                <p class="mt-0.5 text-xs text-subtle">
                    A little help to keep you moving forward
                </p>
            </div>
            <span class="rounded-md bg-muted px-2 py-1 text-xs text-subtle"
                >Preview</span
            >
        </header>
        <div class="flex flex-1 flex-col gap-6 p-5 sm:p-8">
            <p class="text-center text-xs text-subtle">
                Your learning journey, supported.
            </p>
            <div class="flex max-w-xl items-start gap-3">
                <div
                    class="flex size-8 shrink-0 items-center justify-center rounded-lg border border-line text-brand"
                >
                    <SupportIcon name="spark" :size="17" />
                </div>
                <div class="space-y-2">
                    <p class="text-xs font-medium text-subtle">
                        Support assistant
                    </p>
                    <div
                        class="rounded-2xl rounded-tl-sm bg-muted p-4 text-sm leading-7"
                    >
                        Hi {{ name }}! Welcome to your support space. Have a
                        question about an order, a payment, or accessing a
                        course? Let’s start here.
                    </div>
                </div>
            </div>
            <div
                v-if="!messages.length"
                class="ml-0 flex flex-wrap gap-2 sm:ml-11"
            >
                <button
                    v-for="suggestion in suggestions"
                    :key="suggestion"
                    class="rounded-lg border border-line bg-surface px-3 py-2 text-xs text-subtle transition-colors hover:border-brand/40 hover:bg-brand/5 hover:text-brand"
                    @click="draft = suggestion"
                >
                    {{ suggestion }} <span aria-hidden="true">↗</span>
                </button>
            </div>
            <div
                role="log"
                aria-live="polite"
                aria-label="Preview messages"
                class="flex max-h-80 flex-col gap-4 overflow-y-auto"
            >
                <div
                    v-for="(message, index) in messages"
                    :key="index"
                    class="ml-auto max-w-[85%] rounded-2xl rounded-tr-sm bg-brand px-5 py-3 text-sm leading-6 break-words text-surface"
                >
                    {{ message }}
                </div>
            </div>
            <p
                v-if="messages.length"
                role="status"
                class="text-center text-xs text-subtle"
            >
                Message added to this preview. Live assistant replies are not
                connected yet.
            </p>
        </div>
        <div class="border-t border-line p-4 sm:px-7 sm:py-5">
            <form
                class="flex items-end gap-3 rounded-xl border border-line bg-surface p-2 focus-within:border-brand focus-within:ring-2 focus-within:ring-brand/10"
                @submit.prevent="sendMessage"
            >
                <label for="chat-message" class="sr-only"
                    >Message the support assistant</label
                >
                <textarea
                    id="chat-message"
                    v-model="draft"
                    rows="2"
                    maxlength="2000"
                    placeholder="Tell us what you need help with…"
                    class="max-h-36 min-h-12 w-full resize-y bg-transparent px-2 py-2 text-sm placeholder:text-subtle focus:outline-none"
                />
                <button
                    class="button-primary mb-0.5 size-10 shrink-0 p-0"
                    :disabled="!draft.trim()"
                    aria-label="Send preview message"
                >
                    <SupportIcon name="send" :size="18" />
                </button>
            </form>
            <p class="mt-3 text-center text-xs text-subtle">
                Preview only · Please don’t share passwords or payment details.
            </p>
        </div>
    </section>
</template>
