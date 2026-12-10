<script setup lang="ts">
import Card from "@/core/components/Card.vue";
import SystemBackupUploadForm from "../forms/SystemBackupUploadForm.vue";

defineEmits<{
    success: [];
}>();

const props = defineProps<{
    init?: boolean;
}>();
</script>

<template>
    <Card title="Upload Backup" class="w-full md:w-3/4">
        <SystemBackupUploadForm :init @succes="$emit('success')" />
    </Card>
</template>
