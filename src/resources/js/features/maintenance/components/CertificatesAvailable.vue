<script setup lang="ts">
import BaseBadge from "@/core/components/badges/BaseBadge.vue";
import Card from "@/core/components/Card.vue";
import { router } from "@inertiajs/vue3";
import { useCertificateHelper } from "@/features/maintenance/composables/certificateHelper";
import { create } from "@/wayfinder/routes/admin/certificates";

const props = defineProps<{
    certificates: Certificate[];
    canDeploy: boolean;
}>();

const { statusClass, statusLabel, sourceLabel } = useCertificateHelper();

const deploy = (certificate: Certificate) => {
    const message =
        "Install the certificate for " +
        certificate.commonName +
        "? This will replace the currently active web certificate.";

    if (!certificate.deployable || !confirm(message)) {
        return;
    }

    router.post(
        "/administration/certificates/" + certificate.id + "/deploy",
        {},
        { preserveScroll: true },
    );
};
</script>

<template>
    <Card
        title="Available certificates"
        sub-title="Validated certificates can be installed on the Tech Bench web server."
    >
        <template #append-title>
            <BaseBadge
                text="Add Certificate"
                icon="plus"
                variant="info"
                :href="create.url()"
            />
        </template>
        <div v-if="certificates.length" class="overflow-x-auto">
            <table class="w-full min-w-190 text-left text-sm">
                <thead>
                    <tr
                        class="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500"
                    >
                        <th class="px-3 py-2 font-semibold">Certificate</th>
                        <th class="px-3 py-2 font-semibold">Source</th>
                        <th class="px-3 py-2 font-semibold">Expires</th>
                        <th class="px-3 py-2 font-semibold">Status</th>
                        <th class="px-3 py-2 text-right font-semibold">
                            Action
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="certificate in certificates"
                        :key="certificate.id"
                        class="border-b border-slate-100 last:border-0"
                    >
                        <td class="px-3 py-3">
                            <p class="font-medium text-slate-800">
                                {{ certificate.commonName }}
                            </p>
                            <p
                                v-if="certificate.issuer"
                                class="text-xs text-slate-500"
                            >
                                {{ certificate.issuer }}
                            </p>
                        </td>
                        <td class="px-3 py-3 text-slate-600">
                            {{ sourceLabel(certificate.source) }}
                        </td>
                        <td class="px-3 py-3 text-slate-600">
                            {{ certificate.expiresAtLabel || "—" }}
                        </td>
                        <td class="px-3 py-3">
                            <span
                                :class="[
                                    'rounded-full px-2.5 py-1 text-xs font-semibold',
                                    statusClass(certificate.status),
                                ]"
                            >
                                {{ statusLabel(certificate.status) }}
                            </span>
                        </td>
                        <td class="px-3 py-3 text-right">
                            <button
                                v-if="canDeploy && certificate.deployable"
                                type="button"
                                class="rounded-md bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-blue-700"
                                @click="deploy(certificate)"
                            >
                                Install
                            </button>
                            <span v-else class="text-xs text-slate-400">—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="text-sm text-slate-600">
            No certificates have been imported or issued yet.
        </p>
    </Card>
</template>
