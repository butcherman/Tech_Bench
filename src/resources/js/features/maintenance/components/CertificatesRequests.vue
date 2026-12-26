<script setup lang="ts">
import Card from "@/core/components/Card.vue";
import FulfilmentForm from "../forms/FulfilmentForm.vue";
import { download } from "@/wayfinder/routes/admin/certificates/requests";
import { ref } from "vue";
import { useCertificateHelper } from "../composables/certificateHelper";

const props = defineProps<{
    certificateRequests: {
        id: number;
        commonName: string;
        sans: string[];
        algorithm: string;
        status: string;
        requestedAtLabel: string | null;
    }[];
}>();

const { statusClass, statusLabel } = useCertificateHelper();

const selectedRequestId = ref<number | null>(null);

const openFulfillment = (requestId: number): void => {
    console.log(requestId);
    selectedRequestId.value = requestId;
};
</script>

<template>
    <Card
        title="Certificate signing requests"
        sub-title="Download a CSR and submit it to your certificate authority. The private key remains stored securely on this server."
    >
        <div v-if="certificateRequests.length" class="overflow-x-auto">
            <table class="w-full min-w-170 text-left text-sm">
                <thead>
                    <tr
                        class="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500"
                    >
                        <th class="px-3 py-2 font-semibold">Common name</th>
                        <th class="px-3 py-2 font-semibold">Key</th>
                        <th class="px-3 py-2 font-semibold">Requested</th>
                        <th class="px-3 py-2 font-semibold">Status</th>
                        <th class="px-3 py-2 text-right font-semibold">CSR</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="item in certificateRequests"
                        :key="item.id"
                        class="border-b border-slate-100 last:border-0"
                    >
                        <td class="px-3 py-3">
                            <p class="font-medium text-slate-800">
                                {{ item.commonName }}
                            </p>
                            <p class="text-xs text-slate-500">
                                {{ item.sans.join(", ") }}
                            </p>
                        </td>
                        <td class="px-3 py-3 text-slate-600">
                            {{ item.algorithm }}
                        </td>
                        <td class="px-3 py-3 text-slate-600">
                            {{ item.requestedAtLabel || "—" }}
                        </td>
                        <td class="px-3 py-3">
                            <span
                                :class="[
                                    'rounded-full px-2.5 py-1 text-xs font-semibold',
                                    statusClass(item.status),
                                ]"
                            >
                                {{ statusLabel(item.status) }}
                            </span>
                        </td>
                        <td class="px-3 py-3 text-right">
                            <a
                                :href="download.url(item.id)"
                                class="font-semibold text-blue-700 hover:text-blue-900"
                            >
                                Download
                            </a>
                            <button
                                v-if="item.status === 'pending'"
                                type="button"
                                class="ml-3 font-semibold text-blue-700 hover:text-blue-900 pointer"
                                @click="openFulfillment(item.id)"
                            >
                                Upload issued certificate
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="text-sm text-slate-600">
            No certificate signing requests have been generated.
        </p>
        <div v-if="selectedRequestId">
            <div>
                <h3 class="font-semibold text-slate-800">
                    Fulfil certificate request #{{ selectedRequestId }}
                </h3>
                <p class="text-sm text-slate-600">
                    Paste the issued server certificate and any intermediate
                    certificates returned by your CA. The original private key
                    remains securely stored.
                </p>
            </div>
            <FulfilmentForm
                :selected-request-id
                @cancel="selectedRequestId = null"
            />
        </div>
    </Card>
</template>
