<script setup lang="ts">
import InputWrapper from "../wrappers/InputWrapper.vue";
import { useId } from "vue";
import { useInputHelper } from "../../composables/inputHelper.js";

defineSlots<{
    [key: string]: any;
}>();

const emit = defineEmits<{
    focus: [];
    blur: [];
    change: [modelValue: string | null | undefined];
}>();

const props = defineProps<{
    name: string;

    appendText?: string;
    autocomplete?: string;
    disabled?: boolean;
    errorMessage?: string;
    helpMessage?: string;
    helpVisible?: boolean;
    label?: string;
    placeholder?: string;
    prependText?: string;
    rows?: number;
}>();

const inputValue = defineModel<string | null | undefined>({
    required: true,
});

const { hasFocus, onFocus, onBlur } = useInputHelper(props, emit);

const inputId = useId();
</script>

<template>
    <InputWrapper :error-message :help-message :has-focus :help-visible>
        <label
            v-if="label"
            :for="inputId"
            class="form-label-base"
            :class="{ 'has-focus': hasFocus }"
        >
            {{ label }}
        </label>
        <div class="flex form-input-wrapper" :class="{ 'has-focus': hasFocus }">
            <textarea
                v-model="inputValue"
                type="text"
                class="w-full p-2 form-input"
                :autocomplete="name"
                :disabled="disabled"
                :id="inputId"
                :placeholder="placeholder ?? ''"
                :name="name"
                :rows="rows ?? 4"
                @focus="onFocus"
                @blur="onBlur"
                @change="$emit('change', inputValue)"
            />
        </div>
    </InputWrapper>
</template>
