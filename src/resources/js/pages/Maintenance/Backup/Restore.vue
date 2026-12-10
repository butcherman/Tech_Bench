<script setup lang="ts">
import BaseButton from "@/core/components/buttons/BaseButton.vue";
import BlankLayout from "@/layouts/BlankLayout.vue";
import { useEcho } from "@laravel/echo-vue";
import { ref } from "vue";
import { router } from "@inertiajs/vue3";
import { logout } from "@/wayfinder/routes";

const props = defineProps<{}>();

const messages = ref<string[]>([]);
const isFinished = ref<boolean>(false);

useEcho(
    "administration-channel",
    ".AdministrationEvent",
    (e: AdministrativeMessage) => {
        console.log(e);

        messages.value.push(e.msg);

        if (e.msg === "Backup Restored Successfully") {
            isFinished.value = true;
        }
    },
);

const goHome = () => {
    router.post(logout.url());
};
</script>

<script lang="ts">
export default { layout: BlankLayout };
</script>
<template>
    <div class="flex flex-col justify-center items-center w-full h-full gap-4">
        <div
            class="h-100 w-full overflow-auto bg-black! text-white rounded-lg p-2"
        >
            <template v-for="msg in messages">
                <pre>{{ msg }}</pre>
            </template>
        </div>
        <BaseButton
            v-if="isFinished"
            class="w-full"
            text="Login Again"
            variant="info"
            @click="goHome"
        />
    </div>
</template>
