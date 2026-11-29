<script setup lang="ts">
import AppLayout from "@/layouts/AppLayout.vue";
import Card from "@/core/components/Card.vue";
import TwoFactorForm from "@/features/auth/forms/TwoFactorForm.vue";
import { confirm } from "@/wayfinder/routes/two-factor/setup/email";

defineOptions({ layout: AppLayout });

const props = defineProps<{}>();
</script>

<template>
    <div>
        <div class="border-b border-slate-300 mb-3 pb-4">
            <h1>Two Factor Email Setup</h1>
        </div>
        <div class="flex justify-center">
            <Card>
                <div class="flex flex-col gap-5 items-center">
                    <h3 class="text-center">
                        A verification email was sent to your Email Address.
                    </h3>
                    <h4 class="text-center">
                        Enter the verirication code to confirm setup.
                    </h4>
                    <TwoFactorForm
                        :allow-remember="false"
                        :submit-route="confirm.url()"
                    />
                </div>
            </Card>
        </div>
    </div>
</template>
