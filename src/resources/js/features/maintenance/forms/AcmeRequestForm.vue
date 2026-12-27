<script setup lang="ts">
import SubmitButton from "@/core/components/buttons/SubmitButton.vue";
import TextInput from "@/core/forms/components/validatedInputs/TextInput.vue";
import VueForm from "@/core/forms/components/VueForm.vue";
import { object, string } from "yup";
import { request } from "@/wayfinder/routes/admin/certificates/acme";

defineEmits<{
    success: [];
}>();

const initValues = {
    contact_email: "",
};
const schema = object({
    contact_email: string().email().required(),
});
</script>

<template>
    <VueForm
        name="form"
        :initial-values="initValues"
        :validation-schema="schema"
        :submit-route="request.url()"
        submit-method="post"
        @success="$emit('success')"
    >
        <TextInput
            name="contact_email"
            label="Certificate Notification Email"
        />
        <template #submit-button>
            <div class="flex justify-end border-t border-slate-100 pt-3">
                <SubmitButton text="Request Let's Encrypt Certificate" />
            </div>
        </template>
    </VueForm>
</template>
