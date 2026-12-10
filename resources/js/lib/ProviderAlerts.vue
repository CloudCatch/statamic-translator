<script setup>
import { Alert } from '@statamic/cms/ui';

defineProps({ alerts: { type: Array, default: () => [] } });
</script>

<template>
    <div v-if="alerts.length" class="lp-stack" style="margin-bottom: 1rem">
        <Alert v-for="a in alerts" :key="a.id" variant="warning" :text="a.message" />
    </div>
</template>
