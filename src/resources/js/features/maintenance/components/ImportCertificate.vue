<script setup lang="ts">
import Card from "@/core/components/Card.vue";
import ImportCertificateForm from "../forms/ImportCertificateForm.vue";
</script>

<template>
    <Card title="Import Certificate">
        <div>Validated Certs</div>
        <div>
            <ImportCertificateForm />
        </div>
    </Card>
</template>
