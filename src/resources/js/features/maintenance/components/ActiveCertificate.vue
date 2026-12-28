<script setup lang="ts">
import Card from "@/core/components/Card.vue";

const props = defineProps<{
    activeCertificate: Certificate | null;
}>();
</script>

<template>
    <Card title="Installed Certificate">
        <div v-if="activeCertificate">{{ activeCertificate }}</div>
        <p v-else class="text-sm text-slate-600">
            No certificate is currently recorded as active. The web server may
            still be using its initial self-signed certificate.
        </p>
    </Card>
</template>
