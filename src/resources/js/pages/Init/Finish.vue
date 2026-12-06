<script setup lang="ts">
import AdminWatcher from "@/features/maintenance/components/AdminWatcher.vue";
import Card from "@/core/components/Card.vue";
import AuthLayout from "@/layouts/AuthLayout.vue";
import { dataGet } from "@/core/utilities/axiosWrapper";
import { index } from "@/wayfinder/routes/admin";
import { onMounted } from "vue";
import { router } from "@inertiajs/vue3";
import { saveSetup } from "@/wayfinder/routes/init";
import InitLayout from "@/layouts/InitLayout.vue";
import AtomLoader from "@/core/components/loaders/AtomLoader.vue";

defineOptions({ layout: InitLayout });

onMounted(() => {
    console.log("loading");
    dataGet(saveSetup.url()).then((res) => {
        if (res) {
            router.get(index.url());
        }
    });
});
</script>

<template>
    <div class="flex flex-col justify-center p-2 gap-2">
        <h1 class="border-b border-slate-300">Completing Setup</h1>
        <!-- <AdminWatcher /> -->
        <AtomLoader />
    </div>
</template>
