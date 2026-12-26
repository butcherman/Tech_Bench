<script setup lang="ts">
import Card from "@/core/components/Card.vue";
import GenerateCsrForm from "../forms/GenerateCsrForm.vue";

const props = defineProps<{
    defaultHostname: string;
}>();
</script>

<template>
    <Card
        title="Generate a CSR"
        sub-title="Create a certificate signing request for a public or private certificate authority."
    >
        <div
            class="rounded-md border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900 mb-4"
        >
            Tech Bench generates and securely retains the private key. Only the
            CSR is downloadable. Generating a request does not modify or replace
            the installed certificate.
        </div>
        <GenerateCsrForm :default-hostname />
    </Card>
</template>
