<script setup lang="ts">
import AcmeRequestForm from "../forms/AcmeRequestForm.vue";
import Card from "@/core/components/Card.vue";

const props = defineProps<{
    defaultHostname: string;
    acmeEnabled: boolean;
    acmeAccount: AcmeAccount | null;
    acmeAttempts: AcmeAttempt[];
}>();
</script>

<template>
    <Card
        title="Let's Encrypt"
        sub-title="Request a trusted certificate for the Tech Bench hostname. Tech Bench handles the CSR, private key, ACME account, and domain validation."
    >
        <div
            v-if="!acmeEnabled"
            class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900"
        >
            Let's Encrypt issuance is currently disabled by the application
            administrator.
        </div>
        <div v-else class="flex flex-col gap-3">
            <p class="text-sm text-slate-600">
                This will request a certificate for
                <strong>{{ defaultHostname }}</strong
                >. The hostname must resolve publicly to this server, and
                inbound TCP port 80 must reach Tech Bench.
            </p>
            <AcmeRequestForm />
        </div>
    </Card>
</template>
