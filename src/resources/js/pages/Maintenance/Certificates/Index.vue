<script setup lang="ts">
import AppLayout from "@/layouts/AppLayout.vue";
import CertificateDeploymentActivity from "@/features/maintenance/components/CertificateDeploymentActivity.vue";
import CertificateInstalled from "@/features/maintenance/components/CertificateInstalled.vue";
import CertificatesAvailable from "@/features/maintenance/components/CertificatesAvailable.vue";
import CertificatesRequests from "@/features/maintenance/components/CertificatesRequests.vue";
import AcmeAttempts from "@/features/maintenance/components/AcmeAttempts.vue";

defineOptions({ layout: AppLayout });

const props = defineProps<{
    activeCertificate: Certificate | null;
    deploymentEvents: {
        id: number;
        certificateId: number | null;
        eventType: string;
        status: string;
        message: string | null;
        createdAtLabel: string | null;
    }[];
    certificates: Certificate[];
    canDeploy: boolean;
    certificateRequests: {
        id: number;
        commonName: string;
        sans: string[];
        algorithm: string;
        status: string;
        requestedAtLabel: string | null;
    }[];
    acmeAttempts: AcmeAttempt[];
}>();
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="border-b border-slate-300 pb-3">
            <h1>SSL Certificates</h1>
            <p>
                Keep the Tech Bench web interface secure. Upload a certificate,
                create a signing request, or configure Let’s Encrypt.
            </p>
        </div>

        <CertificateInstalled :active-certificate />
        <CertificatesAvailable :certificates :can-deploy />
        <AcmeAttempts :acme-attempts />
        <CertificateDeploymentActivity :deployment-events />
        <CertificatesRequests :certificate-requests />
    </div>
</template>
