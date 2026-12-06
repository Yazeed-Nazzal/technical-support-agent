<script setup lang="ts">
defineProps<{ value: unknown }>();
</script>

<template>
    <pre
        dir="ltr"
        class="max-h-72 overflow-auto rounded-lg border border-line bg-canvas p-3 text-xs leading-relaxed break-words whitespace-pre-wrap text-ink"
        >{{ JSON.stringify(value, null, 2) ?? 'Unavailable' }}</pre>
</template>
