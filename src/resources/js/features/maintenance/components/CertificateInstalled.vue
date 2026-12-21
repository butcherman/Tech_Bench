<script setup lang="ts">
import Card from "@/core/components/Card.vue";
import { useCertificateHelper } from "@/features/maintenance/composables/certificateHelper";

const props = defineProps<{
    activeCertificate: Certificate | null;
}>();

const { statusClass, statusLabel, sourceLabel } = useCertificateHelper();
</script>

<template>
    <Card title="Currently installed certificate">
        <template v-if="activeCertificate">
            <div class="flex flex-col gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="text-lg font-semibold text-slate-800">
                        {{ activeCertificate.commonName }}
                    </h2>
                    <span
                        :class="[
                            'rounded-full px-2.5 py-1 text-xs font-semibold',
                            statusClass(activeCertificate.status),
                        ]"
                    >
                        {{ statusLabel(activeCertificate.status) }}
                    </span>
                </div>
                <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-slate-500">Issuer</dt>
                        <dd class="font-medium text-slate-800">
                            {{ activeCertificate.issuer || "Not available" }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-slate-500">Expires</dt>
                        <dd class="font-medium text-slate-800">
                            {{
                                activeCertificate.expiresAtLabel ||
                                "Not available"
                            }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-slate-500">Installed</dt>
                        <dd class="font-medium text-slate-800">
                            {{
                                activeCertificate.activatedAtLabel ||
                                "Not available"
                            }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-slate-500">Source</dt>
                        <dd class="font-medium text-slate-800">
                            {{ sourceLabel(activeCertificate.source) }}
                        </dd>
                    </div>
                </dl>
                <div
                    v-if="activeCertificate.fingerprint"
                    class="border-t border-slate-100 pt-3"
                >
                    <p class="text-xs text-slate-500">SHA-256 fingerprint</p>
                    <p class="break-all font-mono text-xs text-slate-700">
                        {{ activeCertificate.fingerprint }}
                    </p>
                </div>
            </div>
        </template>
        <p v-else class="text-sm text-slate-600">
            No certificate is currently recorded as active. The web server may
            still be using its initial self-signed certificate.
        </p>
    </Card>
</template>
