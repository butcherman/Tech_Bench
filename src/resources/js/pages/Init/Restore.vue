<script setup lang="ts">
import BaseButton from "@/core/components/buttons/BaseButton.vue";
import BlankLayout from "@/layouts/BlankLayout.vue";
import Card from "@/core/components/Card.vue";
import SystemBackupUpload from "@/features/maintenance/components/SystemBackupUpload.vue";
import { ref } from "vue";
import { welcome } from "@/wayfinder/routes/init";
import { show } from "@/wayfinder/routes/init/restore";
import { dataGet } from "@/core/utilities/axiosWrapper";
import { router } from "@inertiajs/vue3";
import { complete } from "@/wayfinder/routes/init/restore";

defineOptions({ layout: BlankLayout });

const props = defineProps<{}>();

const uploadComplete = ref(false);
const uploadName = ref();

const getBackup = async () => {
    let res = await dataGet<BackupInfo>(show.url());

    if (res) {
        uploadName.value = res.backup_name;
        uploadComplete.value = true;
        console.log(res.backup_name);
    }
};

const recoverBackup = () => {
    let data = {
        selected: uploadName.value,
    };

    router.put(complete.url(), data);
};
</script>

<template>
    <div class="flex justify-center w-full m-4">
        <Card v-if="uploadComplete" class="w-full md:w-3/4">
            <h2 class="text-center text-danger">BACKUP LOADED</h2>
            <p class="text-center">
                Are you sure you want to recover this backup?
            </p>
            <p class="text-center">
                {{ uploadName }}
            </p>
            <div class="flex gap-4 justify-center">
                <BaseButton
                    text="Recover Backup"
                    variant="success"
                    @click="recoverBackup"
                />
                <BaseButton
                    text="Go back to setup"
                    variant="warning"
                    :href="welcome.url()"
                />
            </div>
        </Card>
        <SystemBackupUpload v-else init @success="getBackup" />
    </div>
</template>
