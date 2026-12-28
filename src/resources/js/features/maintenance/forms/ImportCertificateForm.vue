<script setup lang="ts">
import SelectInput from "@/core/forms/components/validatedInputs/SelectInput.vue";
import TextAreaInput from "@/core/forms/components/validatedInputs/TextAreaInput.vue";
import VueForm from "@/core/forms/components/VueForm.vue";
import { object, string } from "yup";
import { importMethod } from "@/wayfinder/routes/maint/certs";

defineEmits<{
    success: [];
}>();

const certSources = [
    {
        label: "Manual Certificate",
        value: "manual",
    },
    {
        label: "Internal / Private CA",
        value: "internal_ca",
    },
];

const initValues = {
    source: certSources[0].value,
    certificate: "",
    private_key: "",
    intermediate_chain: "",
    trusted_ca_bundle: "",
};
const schema = object({
    source: string().required().label("Certificate Source"),
    certificate: string().required().label("Server Certificate"),
    private_key: string().required().label("Private Key"),
    intermediate_chain: string().nullable(),
    trusted_ca_bundle: string().nullable(),
});
</script>

<template>
    <VueForm
        name="form"
        :initial-values="initValues"
        :validation-schema="schema"
        :submit-route="importMethod.url()"
        submit-method="post"
        submit-text="Validate and Import"
        @success="$emit('success')"
    >
        <div class="flex flex-col gap-2">
            <SelectInput
                :list="certSources"
                name="source"
                label="Certificate Source"
                text-field="label"
                value-field="value"
            />

            <TextAreaInput
                label="Server Certificate (PEM)"
                placeholder="-----BEGIN CERTIFICATE-----"
                name="certificate"
                :rows="6"
            />

            <div class="flex flex-col gap-1">
                <TextAreaInput
                    label="Private Key (PEM)"
                    placeholder="-----BEGIN CERTIFICATE-----"
                    name="private_key"
                />
                <p class="text-xs text-slate-500">
                    The private key is encrypted for secure storage and is never
                    displayed again after submission.
                </p>
            </div>

            <TextAreaInput
                label="Intermediate certificate chain (optional)"
                placeholder="-----BEGIN CERTIFICATE-----"
                name="intermediate_chain"
            />

            <TextAreaInput
                label="Trusted root CA bundle (optional)"
                placeholder="-----BEGIN CERTIFICATE-----"
                name="trusted_ca_bundle"
            />
        </div>
    </VueForm>
</template>
