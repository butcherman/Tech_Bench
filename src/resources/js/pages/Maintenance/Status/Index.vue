<script setup lang="ts">
import AppLayout from "@/layouts/AppLayout.vue";
import ContainerStatus from "@/features/maintenance/components/ContainerStatus.vue";

defineOptions({ layout: AppLayout });

const props = defineProps<{
    summary: ContainerSummary[];
}>();
</script>

<template>
    <div>
        <ContainerStatus :summary />
    </div>
</template>
