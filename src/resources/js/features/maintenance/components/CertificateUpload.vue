<script setup lang="ts">
import { router, useForm } from "@inertiajs/vue3";
import { ref } from "vue";
import Card from "@/core/components/Card.vue";
import CertificateImportForm from "../forms/CertificateImportForm.vue";

const props = defineProps<{
    profile: CertificateProfile | null;
    defaultHostname: string;
    acmeAccount: {
        status: string;
        contactEmail: string;
        registeredAtLabel: string | null;
    } | null;
}>();
</script>

<template>
    <Card
        title="Import an existing certificate"
        sub-title="Import and validate a certificate for the configured hostname."
    >
        <div
            class="rounded-md border border-blue-100 bg-blue-50 p-3 mb-3 text-sm text-blue-900"
        >
            Importing a certificate does not install it or change the
            certificate currently in use. After validation, the certificate will
            appear on the Certificates page and can be installed separately.
        </div>
        <CertificateImportForm />
    </Card>
</template>
