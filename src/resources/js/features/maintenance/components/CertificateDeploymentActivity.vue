<script setup lang="ts">
import Card from "@/core/components/Card.vue";
import { useCertificateHelper } from "@/features/maintenance/composables/certificateHelper";

const props = defineProps<{
    deploymentEvents: {
        id: number;
        certificateId: number | null;
        eventType: string;
        status: string;
        message: string | null;
        createdAtLabel: string | null;
    }[];
}>();

const { statusLabel } = useCertificateHelper();

const deploymentEventLabels: Record<string, string> = {
    "certificate.deployed": "Certificate installed",
    "certificate.deployment_failed": "Installation failed",
    "certificate.deployment_state_sync_failed":
        "Activation state needs reconciliation",
    "certificate.deployment_state_reconciled": "Activation state reconciled",
};

const deploymentEventLabel = (eventType: string) =>
    deploymentEventLabels[eventType] ?? statusLabel(eventType);

const deploymentEventStatusClass = (status: string) => {
    if (status === "success") return "bg-green-100 text-green-800";
    if (status === "failed") return "bg-red-100 text-red-800";
    if (status === "warning") return "bg-amber-100 text-amber-800";

    return "bg-slate-100 text-slate-600";
};
</script>

<template>
    <Card
        title="Recent deployment activity"
        sub-title="Installation and recovery events for the Tech Bench web certificate."
    >
        <div
            v-if="deploymentEvents.length"
            class="flex flex-col divide-y divide-slate-100"
        >
            <div
                v-for="event in deploymentEvents"
                :key="event.id"
                class="flex flex-col gap-2 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-start sm:justify-between"
            >
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="font-medium text-slate-800">
                            {{ deploymentEventLabel(event.eventType) }}
                        </p>
                        <span
                            :class="[
                                'rounded-full px-2 py-0.5 text-xs font-semibold',
                                deploymentEventStatusClass(event.status),
                            ]"
                        >
                            {{ statusLabel(event.status) }}
                        </span>
                    </div>
                    <p v-if="event.message" class="mt-1 text-sm text-slate-600">
                        {{ event.message }}
                    </p>
                    <p
                        v-if="event.certificateId"
                        class="mt-1 text-xs text-slate-500"
                    >
                        Certificate #{{ event.certificateId }}
                    </p>
                </div>
                <p class="shrink-0 text-xs text-slate-500">
                    {{ event.createdAtLabel || "Date unavailable" }}
                </p>
            </div>
        </div>
        <p v-else class="text-sm text-slate-600">
            No deployment activity has been recorded.
        </p>
    </Card>
</template>
