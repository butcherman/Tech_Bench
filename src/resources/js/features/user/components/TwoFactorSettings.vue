<script setup lang="ts">
import BaseButton from "@/core/components/buttons/BaseButton.vue";
import BooleanBadge from "@/core/components/badges/BooleanBadge.vue";
import Modal from "@/core/components/Modal.vue";
import verifyModal from "@/core/features/verifyModal";
import { computed, ref } from "vue";
import { index, destroy } from "@/wayfinder/routes/two-factor/setup";
import { router } from "@inertiajs/vue3";
import { dataGet } from "@/core/utilities/axiosWrapper";
import { recoveryCodes } from "@/wayfinder/routes/two-factor";

const props = defineProps<{
    current_user: User;
    twoFa: {
        allowSaveDevice: boolean;
        allowAuthenticator: boolean;
        allowEmail: boolean;
        currentVia: MultiFactorMethod | null;
        devices: UserDevice[];
        enabled: boolean;
    };
}>();

const mfaStatus = computed(() => (props.twoFa.currentVia ? true : false));
const savedDeviceCount = computed(() => props.twoFa.devices.length);

const onResetMfa = () => {
    verifyModal(
        "MFA Method will be removed.  If MFA is required, you will be redirected to setup MFA again",
        "Are you sure?",
    ).then((res) => {
        if (res && props.twoFa.currentVia) {
            router.delete(
                destroy.url([
                    props.twoFa.currentVia,
                    props.current_user.username,
                ]),
            );
        }
    });
};

const showRecoveryModal = ref<boolean>(false);
const recoveryCodeList = ref<string[]>([]);
const onShowRecoveryCodes = async () => {
    console.log("show codes");
    let code = await dataGet<string[]>(recoveryCodes.url());

    if (code) {
        recoveryCodeList.value = code;
        showRecoveryModal.value = true;
    }
};
</script>

<template>
    <div class="flex flex-col gap-4">
        <p class="text-center">
            Protect your account with an additional authentication method.
        </p>
        <div>
            <h6 class="text-muted">MFA Status</h6>
            <div>
                <BooleanBadge :value="mfaStatus" />
                {{ mfaStatus ? "Active" : "Disabled" }}
            </div>
        </div>
        <div v-if="mfaStatus" class="flex flex-col gap-4">
            <p>
                You are currently using {{ twoFa.currentVia }} as your MFA
                Method.
            </p>
            <div>
                <BaseButton
                    text="Reset MFA"
                    variant="info"
                    size="sm"
                    @click="onResetMfa"
                />
            </div>
            <div v-if="twoFa.currentVia === 'authenticator'">
                <h6 class="text-muted">Recovery Codes</h6>
                <BaseButton
                    text="View Recovery Codes"
                    size="sm"
                    variant="info"
                    @click="onShowRecoveryCodes"
                />
            </div>
            <div v-if="twoFa.allowSaveDevice">
                <h6 class="text-muted">Saved Devices</h6>
                <div>{{ savedDeviceCount }} devices are currently trusted.</div>
            </div>
        </div>
        <div v-else>
            <BaseButton
                class="mt-4"
                size="sm"
                text="Setup MFA"
                variant="warning"
                :href="index.url()"
            />
        </div>
        <Modal
            v-model="showRecoveryModal"
            title="Store these Recovery Codes in a safe place.  They can be used if you lose access to your Authenticator App"
        >
            <div v-for="code in recoveryCodeList" :key="code">
                {{ code }}
            </div>
        </Modal>
    </div>
</template>
