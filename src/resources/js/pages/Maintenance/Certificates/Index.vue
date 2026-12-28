<script setup lang="ts">
import ActiveCertificate from "@/features/maintenance/components/ActiveCertificate.vue";
import ImportCertificate from "@/features/maintenance/components/ImportCertificate.vue";
import AppLayout from "@/layouts/AppLayout.vue";
import { ref, reactive, onMounted } from "vue";

defineOptions({ layout: AppLayout });

const props = defineProps<{
    activeCertificate: Certificate | null;
}>();
</script>

<template>
    <div class="flex flex-col gap-3">
        <div class="border-b border-slate-300 pb-3">
            <h1>SSL Certificates</h1>
            <p>
                Keep the Tech Bench web interface secure. Upload a certificate,
                create a signing request, or configure Let’s Encrypt.
            </p>
        </div>
        <ActiveCertificate :active-certificate />
        <!-- <ImportCertificate /> -->
    </div>
</template>
