<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { nextTick, onUnmounted, ref, watch } from 'vue';
import { chatStore } from '@/routes';
import SupportIcon from './SupportIcon.vue';

type ChatMessage = { role: 'user' | 'assistant'; content: string };
const props = withDefaults(
    defineProps<{ name: string; initialMessages?: ChatMessage[] }>(),
    { initialMessages: () => [] },
);
const messages = ref<ChatMessage[]>([...props.initialMessages]);
const form = useHttp<
    { message: string; request_id: string },
    {
        status: boolean;
        data: {
            assistant_reply: {
                type: 'answer' | 'needs_information' | 'diagnosis';
                message: string;
                missing_fields: string[];
            };
            ticket_preview: TicketPreview | null;
        };
    }
>({ message: '', request_id: '' });
type TicketPreview = {
    subject: string;
    description: string;
    category: string;
    priority: string;
    order_id: number | null;
};
const preview = ref<{ id: string; ticket: TicketPreview } | null>(null);
const decisionForm = useHttp<
    { request_id: string; decision: 'approve' | 'reject' },
    { data: { ticket_number: string | null } }
>({ request_id: '', decision: 'reject' });

/** Submit the student's explicit decision for the stored ticket preview. */
async function decide(decision: 'approve' | 'reject'): Promise<void> {
    if (!preview.value || decisionForm.processing) return;
    error.value = '';
    decisionForm.request_id = preview.value.id;
    decisionForm.decision = decision;
    try {
        const result = await decisionForm.post(chatStore.url());
        preview.value = null;
        messages.value.push({
            role: 'assistant',
            content: result.data.ticket_number
                ? 'تم فتح التذكرة. رقمها: ' + result.data.ticket_number
                : 'تمام، ألغينا فتح التذكرة.',
        });
    } catch {
        error.value =
            'ما قدرنا نسجّل قرارك. تأكد إن المعاينة لسه صالحة وحاول مرة ثانية.';
    }
}

const submittedMessage = ref('');
const error = ref('');
const pendingMessage = ref('');
const messageLog = ref<HTMLElement | null>(null);
const suggestions = ['Check my order status', 'Help with a payment'];

/** Keep new messages and the pending response visible within the conversation. */
async function scrollToLatest(): Promise<void> {
    await nextTick();
    messageLog.value?.scrollTo({
        top: messageLog.value.scrollHeight,
        behavior: 'smooth',
    });
}
watch(() => [messages.value.length, form.processing], scrollToLatest);
onUnmounted(() => form.cancel());

/** Send a student message to the agent, retaining the draft when a request fails. */
async function sendMessage(): Promise<void> {
    if (!form.message.trim() || form.processing) return;
    if (!form.request_id || submittedMessage.value !== form.message) {
        form.request_id = crypto.randomUUID();
        submittedMessage.value = form.message;
    }
    error.value = '';
    form.clearErrors();
    pendingMessage.value = form.message.trim();
    try {
        await form.post(chatStore.url(), {
            onSuccess: (response) => {
                messages.value.push(
                    { role: 'user', content: pendingMessage.value },
                    {
                        role: 'assistant',
                        content: response.data.assistant_reply.message,
                    },
                );
                if (response.data.ticket_preview) {
                    preview.value = {
                        id: form.request_id,
                        ticket: response.data.ticket_preview,
                    };
                }
                form.reset();
            },
            onHttpException: (response) => {
                error.value =
                    response.status === 401 || response.status === 419
                        ? 'Your session has expired. Refresh the page and sign in again.'
                        : response.status === 409
                          ? 'This message is still being processed or its request ID has already been used. Retry the unchanged message shortly.'
                          : response.status === 429
                            ? 'You’re sending messages too quickly. Please wait a minute.'
                            : 'The support assistant is unavailable. Please try again.';
            },
            onNetworkError: () => {
                error.value =
                    'Could not connect. Check your connection and try again.';
            },
        });
    } catch {
        if (!error.value && !form.hasErrors)
            error.value = 'Your message could not be sent. Please try again.';
    } finally {
        pendingMessage.value = '';
    }
}
</script>

<template>
    <section
        class="panel flex min-h-[590px] flex-col overflow-hidden"
        aria-label="Agent chat"
        :aria-busy="form.processing"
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
                    Help with your orders and payments
                </p>
            </div>
            <span class="rounded-md bg-brand/10 px-2 py-1 text-xs text-brand"
                >AI assistant</span
            >
        </header>
        <div class="flex flex-1 flex-col gap-6 p-5 sm:p-8">
            <p class="text-center text-xs text-subtle">
                Your learning journey, supported.
            </p>
            <div
                v-if="!messages.length"
                class="flex max-w-xl items-start gap-3"
            >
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
                        dir="auto"
                        class="rounded-2xl rounded-tl-sm bg-muted p-4 text-sm leading-7"
                    >
                        Hi {{ name }}! I can help check your order status and
                        payment attempts. Tell me what you need help with and
                        include your numeric order ID if you have it.
                    </div>
                </div>
            </div>
            <div
                v-if="!messages.length && !form.processing"
                class="flex flex-wrap gap-2 sm:ml-11"
            >
                <button
                    v-for="suggestion in suggestions"
                    :key="suggestion"
                    class="rounded-lg border border-line bg-surface px-3 py-2 text-xs text-subtle transition-colors hover:border-brand/40 hover:bg-brand/5 hover:text-brand"
                    @click="form.message = suggestion"
                >
                    {{ suggestion }} <span aria-hidden="true">↗</span>
                </button>
            </div>
            <div
                ref="messageLog"
                role="log"
                aria-live="polite"
                aria-label="Support conversation"
                class="flex max-h-[480px] flex-col gap-4 overflow-y-auto p-1"
            >
                <div
                    v-for="(message, index) in messages"
                    :key="index"
                    class="max-w-[90%] space-y-1 sm:max-w-[85%]"
                    :class="message.role === 'user' ? 'ml-auto' : 'mr-auto'"
                >
                    <p
                        class="text-xs text-subtle"
                        :class="message.role === 'user' ? 'text-right' : ''"
                    >
                        {{
                            message.role === 'user'
                                ? 'You'
                                : 'Support assistant'
                        }}
                    </p>
                    <div
                        dir="auto"
                        class="rounded-2xl px-5 py-3 text-sm leading-7 break-words whitespace-pre-wrap"
                        :class="
                            message.role === 'user'
                                ? 'rounded-tr-sm bg-brand text-surface'
                                : 'rounded-tl-sm bg-muted text-ink'
                        "
                    >
                        {{ message.content }}
                    </div>
                </div>
                <div
                    v-if="form.processing"
                    dir="auto"
                    class="ml-auto max-w-[85%] rounded-2xl rounded-tr-sm bg-brand px-5 py-3 text-sm leading-7 break-words whitespace-pre-wrap text-surface"
                >
                    {{ pendingMessage }}
                </div>
                <p
                    v-if="form.processing"
                    role="status"
                    class="flex items-center gap-2 text-sm text-subtle"
                >
                    <span
                        class="size-2 animate-pulse rounded-full bg-brand"
                    />Checking your request…
                </p>
            </div>
        </div>
        <section
            v-if="preview"
            class="border-t border-line p-5"
            dir="rtl"
            aria-label="معاينة التذكرة"
        >
            <h3 class="font-semibold">راجع التذكرة قبل الإرسال</h3>
            <p>{{ preview.ticket.subject }}</p>
            <p class="whitespace-pre-wrap" dir="auto">
                {{ preview.ticket.description }}
            </p>
            <p>
                {{ preview.ticket.category }} · {{ preview.ticket.priority }} ·
                {{ preview.ticket.order_id ?? 'بدون طلب' }}
            </p>
            <div class="mt-3 flex gap-2">
                <button
                    type="button"
                    class="button-primary"
                    :disabled="decisionForm.processing"
                    @click="decide('approve')"
                >
                    وافق وافتح التذكرة
                </button>
                <button
                    type="button"
                    class="button-secondary"
                    :disabled="decisionForm.processing"
                    @click="decide('reject')"
                >
                    إلغاء
                </button>
            </div>
        </section>
        <div class="border-t border-line p-4 sm:px-7 sm:py-5">
            <p
                v-if="error || form.errors.message"
                id="chat-error"
                role="alert"
                class="mb-3 rounded-lg bg-danger/10 p-3 text-sm text-danger-ink"
            >
                {{ error || form.errors.message }}
            </p>
            <form
                class="flex items-end gap-3 rounded-xl border border-line bg-surface p-2 focus-within:border-brand focus-within:ring-2 focus-within:ring-brand/10"
                @submit.prevent="sendMessage"
            >
                <label for="chat-message" class="sr-only"
                    >Message the support assistant</label
                >
                <textarea
                    id="chat-message"
                    v-model="form.message"
                    :readonly="form.processing"
                    :aria-invalid="!!form.errors.message"
                    :aria-describedby="
                        error || form.errors.message ? 'chat-error' : undefined
                    "
                    rows="2"
                    maxlength="2000"
                    placeholder="Tell us what you need help with…"
                    class="max-h-36 min-h-12 w-full resize-y bg-transparent px-2 py-2 text-sm placeholder:text-subtle focus:outline-none"
                />
                <button
                    class="button-primary mb-0.5 size-10 shrink-0 p-0"
                    :disabled="!form.message.trim() || form.processing"
                    aria-label="Send message"
                >
                    <SupportIcon name="send" :size="18" />
                </button>
            </form>
            <p class="mt-3 text-center text-xs text-subtle">
                AI can make mistakes. Please don’t share passwords or payment
                details.
            </p>
        </div>
    </section>
</template>
