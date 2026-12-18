<script setup lang="ts">
import AuthenticatorRecoveryCodeForm from "@/features/auth/forms/AuthenticatorRecoveryCodeForm.vue";
import AuthLayout from "@/layouts/AuthLayout.vue";
import TwoFactorForm from "@/features/auth/forms/TwoFactorForm.vue";
import { computed, ref } from "vue";
import { store } from "@/wayfinder/routes/two-factor/login";

defineOptions({ layout: AuthLayout });

const props = defineProps<{
    allowRemember: boolean;
    via: MultiFactorMethod;
}>();

const showAuthenticatorRecoverCode = ref(false);

const mfaText = computed<string>(() => {
    if (showAuthenticatorRecoverCode.value) {
        return "Use recovery code";
    }

    return {
        email: "A verification code has been sent to your email",
        authenticator:
            "Please input the verification code from your Authenticator App",
    }[props.via];
});
</script>

<template>
    <div class="flex flex-col gap-5">
        <h3 class="text-center">Multi-Factor Authentication</h3>
        <h5 class="text-center">{{ mfaText }}</h5>
        <div v-if="showAuthenticatorRecoverCode">
            <AuthenticatorRecoveryCodeForm />
            <p
                class="text-blue-400 text-center pointer"
                @click="showAuthenticatorRecoverCode = false"
            >
                Use authenticator app instead
            </p>
        </div>
        <div v-else>
            <TwoFactorForm
                :allow-remember="allowRemember"
                :submit-route="store.url()"
            />
            <div v-if="via === 'authenticator'" class="mt-4">
                <p class="text-center">
                    Having troubles accessing your authenticator?
                </p>
                <p
                    class="text-blue-400 text-center pointer"
                    @click="showAuthenticatorRecoverCode = true"
                >
                    Use a recovery code instead
                </p>
            </div>
        </div>
    </div>
</template>
