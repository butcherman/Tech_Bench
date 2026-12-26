<script setup lang="ts">
import AcmeEnrollment from "@/features/maintenance/components/AcmeEnrollment.vue";
import AppLayout from "@/layouts/AppLayout.vue";
import Card from "@/core/components/Card.vue";
import CertificateUpload from "@/features/maintenance/components/CertificateUpload.vue";
import GenerateCsr from "@/features/maintenance/components/GenerateCsr.vue";
import { ref, computed } from "vue";

defineOptions({ layout: AppLayout });

const props = defineProps<{
    profile: CertificateProfile | null;
    defaultHostname: string;
    acmeAccount: {
        status: string;
        contactEmail: string;
        registeredAtLabel: string | null;
    } | null;
}>();

const uploadOptions: CertUploadOption[] = [
    {
        label: "Import Certificate",
        value: "upload",
    },
    {
        label: "Generate CSR",
        value: "csr",
    },
    {
        label: "Let's Encrypt",
        value: "acme",
    },
];

const uploadType = ref<CertUploadValue>("upload");

const uploadComponent = computed(() => {
    return {
        acme: AcmeEnrollment,
        csr: GenerateCsr,
        upload: CertificateUpload,
    }[uploadType.value];
});

const isActive = (val: CertUploadValue) => {
    return val === uploadType.value;
};
</script>

<template>
    <div>
        <div class="border-b border-slate-300 mb-3 pb-3">
            <h1>Upload SSL Certificate</h1>
            <p>Select the type of certificate to upload</p>
        </div>
        <div class="flex flex-col md:flex-row gap-3">
            <Card class="flex-1">
                <ul class="flex flex-col gap-3">
                    <li
                        v-for="option in uploadOptions"
                        :key="option.value"
                        class="pointer hover:font-bold"
                        :class="isActive(option.value) ? 'font-semibold' : ''"
                        @click="uploadType = option.value"
                    >
                        {{ option.label }}
                    </li>
                </ul>
            </Card>
            <div class="flex-3">
                <component :is="uploadComponent" v-bind="props" />
            </div>
        </div>
    </div>
</template>
