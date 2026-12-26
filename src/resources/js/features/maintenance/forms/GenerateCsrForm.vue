<script setup lang="ts">
import SelectInput from "@/core/forms/components/validatedInputs/SelectInput.vue";
import TextAreaInput from "@/core/forms/components/validatedInputs/TextAreaInput.vue";
import TextInput from "@/core/forms/components/validatedInputs/TextInput.vue";
import VueForm from "@/core/forms/components/VueForm.vue";
import { number, object, string } from "yup";
import { store } from "@/wayfinder/routes/admin/certificates/requests";

defineEmits<{
    success: [];
}>();

const props = defineProps<{
    defaultHostname: string;
}>();

const algorithmOptions = [
    {
        label: "RSA",
        value: "rsa",
    },
    {
        label: "ECDSA (P-356)",
        value: "ecdsa",
    },
];

const rsaKeySizes = ["2048", "3072", "4096"];

const initValues = {
    common_name: props.defaultHostname,
    sans: props.defaultHostname,
    organization: "",
    organizational_unit: "",
    country: "",
    state: "",
    locality: "",
    email: "",
    key_algorithm: "rsa",
    key_size: "2048",
};
const schema = object({
    common_name: string().required(),
    sans: string().required(),
    organization: string().nullable(),
    organizational_unit: string().nullable(),
    country: string().nullable(),
    state: string().nullable(),
    locality: string().nullable(),
    email: string().nullable(),
    key_algorithm: string().required(),
    key_size: number().when("key_algorithm", {
        is: "rsa",
        then: (schema) => schema.required(),
        otherwise: (schema) => schema.nullable(),
    }),
});
</script>

<template>
    <VueForm
        name="form"
        :initial-values="initValues"
        :validation-schema="schema"
        :submit-route="store.url()"
        submit-method="post"
        submit-text="Generate CSR"
        v-slot="{ values }"
        @success="$emit('success')"
    >
        <div class="flex flex-col gap-4">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <TextInput
                    name="common_name"
                    label="Common Name"
                    placeholder="tech-bench.example.com"
                />
                <div>
                    <TextAreaInput
                        name="sans"
                        placeholder="portal.example.com&#10;www.example.com&#10;*.example.com"
                        label="Subject Alternative Names (SANs)"
                    />
                    <p class="text-xs text-slate-500">
                        Enter one DNS name per line or separate names with
                        commas. Leave blank to use the common name.
                    </p>
                </div>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <SelectInput
                    :list="algorithmOptions"
                    label="Key Algorithm"
                    text-field="label"
                    value-field="value"
                    name="key_algorithm"
                />
                <SelectInput
                    v-show="values.key_algorithm === 'rsa'"
                    :list="rsaKeySizes"
                    name="key_size"
                    label="RSA Key Size"
                />
            </div>
            <details class="rounded-md border border-slate-200 p-3">
                <summary
                    class="cursor-pointer text-sm font-semibold text-slate-700"
                >
                    Additional certificate subject details (optional)
                </summary>
                <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <TextInput name="organization" label="Organization" />
                    <TextInput
                        name="organizational_unit"
                        label="Organizational Unit"
                    />
                    <TextInput
                        name="country"
                        label="Country"
                        placeholder="US"
                    />
                    <TextInput name="state" label="State / Province" />
                    <TextInput name="locality" label="City / Locality" />
                    <TextInput name="email" label="Email Address" />
                </div>
            </details>
        </div>
    </VueForm>
</template>
