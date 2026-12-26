<script setup lang="ts">
import BaseButton from "@/core/components/buttons/BaseButton.vue";
import SubmitButton from "@/core/components/buttons/SubmitButton.vue";
import TextAreaInput from "@/core/forms/components/validatedInputs/TextAreaInput.vue";
import VueForm from "@/core/forms/components/VueForm.vue";
import { fulfill } from "@/wayfinder/routes/admin/certificates/requests";
import { object, string } from "yup";

defineEmits<{
    success: [];
    cancel: [];
}>();

const props = defineProps<{
    selectedRequestId: number;
}>();

const initValues = {
    certificate: "",
    intermediate_chain: "",
    trusted_ca_bundle: "",
};
const schema = object({
    certificate: string().required(),
    intermediate_chain: string().nullable(),
    trusted_ca_bundle: string().nullable(),
});
</script>

<template>
    <VueForm
        name="form"
        :initial-values="initValues"
        :validation-schema="schema"
        :submit-route="fulfill.url(selectedRequestId)"
        submit-method="post"
        @success="$emit('success')"
    >
        <TextAreaInput
            name="certificate"
            label="Issued Server Certificate (PEM)"
            placeholder="-----BEGIN CERTIFICATE-----"
            :rows="6"
        />
        <TextAreaInput
            name="intermediate_chain"
            label="Intermediate Certificate Chain (optional)"
            placeholder="-----BEGIN CERTIFICATE-----"
            :rows="4"
        />
        <TextAreaInput
            name="trusted_ca_bundle"
            label="Trusted Root CA Bundle (optional)"
            placeholder="-----BEGIN CERTIFICATE-----"
            :rows="4"
        />
        <template #submit-button>
            <div class="flex justify-end gap-2 border-t border-slate-200 pt-3">
                <BaseButton text="Cancel" @click="$emit('cancel')" />
                <SubmitButton text="Validate Issued Certificate" />
            </div>
        </template>
    </VueForm>
</template>
