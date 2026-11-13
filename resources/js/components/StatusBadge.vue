<script setup lang="ts">
defineProps<{
    label: string;
    tone?: 'success' | 'warning' | 'danger' | 'info';
}>();
const tones = {
    success: 'bg-success/10 text-success-ink ring-success/20',
    warning: 'bg-warning/10 text-warning-ink ring-warning/20',
    danger: 'bg-danger/10 text-danger-ink ring-danger/20',
    info: 'bg-info/10 text-info-ink ring-info/20',
};
const dots = {
    success: 'bg-success',
    warning: 'bg-warning',
    danger: 'bg-danger',
    info: 'bg-info',
};
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-xs font-medium whitespace-nowrap ring-1 ring-inset"
        :class="tones[tone ?? 'info']"
    >
        <span class="size-1.5 rounded-full" :class="dots[tone ?? 'info']" />{{
            label
        }}
    </span>
</template>
