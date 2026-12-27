<script setup lang="ts">
import Card from "@/core/components/Card.vue";
import { useCertificateHelper } from "../composables/certificateHelper";
import { useForm } from "@inertiajs/vue3";
import { processAndIssue } from "@/wayfinder/routes/admin/certificates/acme";

const props = defineProps<{
    acmeAttempts: AcmeAttempt[];
}>();

const { statusClass, statusLabel } = useCertificateHelper();

const copyText = (value: string) => {
    if (navigator.clipboard) {
        void navigator.clipboard.writeText(value);
    }
};

const acmeActionForm = useForm({});

const acmeAction = (attemptId: number) => {
    acmeActionForm.clearErrors();
    acmeActionForm.post(processAndIssue.url(attemptId));
};
</script>

<template>
    <Card title="ACME issuance attempts">
        <div v-if="acmeAttempts.length" class="flex flex-col gap-3">
            <div
                v-for="attempt in acmeAttempts"
                :key="attempt.id"
                class="rounded-lg border border-slate-200 p-3"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="font-semibold text-slate-800">
                            {{ attempt.commonName || "Certificate request" }}
                        </p>
                        <p class="text-xs text-slate-500">
                            Attempt #{{ attempt.id }} ·
                            {{ attempt.challengeType.toUpperCase()
                            }}<span v-if="attempt.expiresAtLabel">
                                · Challenge expires
                                {{ attempt.expiresAtLabel }}</span
                            >
                        </p>
                        <p
                            v-if="attempt.renewalCertificate"
                            class="mt-1 text-xs font-medium text-amber-700"
                        >
                            Renewal for certificate #{{
                                attempt.renewalCertificate.id
                            }}
                            ({{ attempt.renewalCertificate.commonName }}) ·
                            Current certificate expires
                            {{
                                attempt.renewalCertificate.expiresAtLabel ||
                                "date unavailable"
                            }}
                        </p>
                    </div>
                    <span
                        :class="[
                            'rounded-full px-2.5 py-1 text-xs font-semibold',
                            statusClass(attempt.status),
                        ]"
                        >{{ statusLabel(attempt.status) }}</span
                    >
                </div>

                <div
                    v-if="attempt.challenges.length"
                    class="mt-3 flex flex-col gap-3"
                >
                    <div
                        v-for="challenge in attempt.challenges"
                        :key="challenge.identifier"
                        class="rounded-md bg-slate-50 p-3"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <p class="font-medium text-slate-800">
                                {{ challenge.identifier }}
                            </p>
                            <span class="text-xs text-slate-500">{{
                                statusLabel(challenge.status)
                            }}</span>
                        </div>
                        <template
                            v-if="
                                attempt.challengeType === 'dns-01' &&
                                challenge.recordName &&
                                challenge.value
                            "
                        >
                            <p class="mt-2 text-xs text-slate-600">
                                Publish this TXT record with your DNS provider.
                                If the provider automatically appends your
                                domain name, enter only the host portion it
                                requests.
                            </p>
                            <div
                                class="mt-1 grid grid-cols-1 gap-2 sm:grid-cols-2"
                            >
                                <div>
                                    <p
                                        class="text-xs font-semibold text-slate-600"
                                    >
                                        Record name
                                    </p>
                                    <p
                                        class="break-all font-mono text-xs text-slate-800"
                                    >
                                        {{ challenge.recordName }}
                                    </p>
                                </div>
                                <div>
                                    <p
                                        class="text-xs font-semibold text-slate-600"
                                    >
                                        TXT value
                                    </p>
                                    <p
                                        class="break-all font-mono text-xs text-slate-800"
                                    >
                                        {{ challenge.value }}
                                    </p>
                                </div>
                            </div>
                            <div class="mt-2 flex flex-wrap gap-3">
                                <button
                                    type="button"
                                    class="text-xs font-semibold text-blue-700 hover:text-blue-900"
                                    @click="
                                        copyText(challenge.recordName || '')
                                    "
                                >
                                    Copy record name
                                </button>
                                <button
                                    type="button"
                                    class="text-xs font-semibold text-blue-700 hover:text-blue-900"
                                    @click="copyText(challenge.value || '')"
                                >
                                    Copy TXT value
                                </button>
                            </div>
                        </template>
                        <template
                            v-else-if="
                                attempt.challengeType === 'http-01' &&
                                challenge.path &&
                                challenge.value
                            "
                        >
                            <p class="mt-2 text-xs text-slate-500">
                                Tech Bench serves this response at the following
                                HTTP URL:
                            </p>
                            <p
                                class="mt-1 break-all font-mono text-xs text-slate-800"
                            >
                                http://{{ challenge.identifier
                                }}{{ challenge.path }}
                            </p>
                            <p
                                class="mt-2 text-xs font-semibold text-slate-600"
                            >
                                Expected response body
                            </p>
                            <p
                                class="break-all font-mono text-xs text-slate-800"
                            >
                                {{ challenge.value }}
                            </p>
                            <button
                                type="button"
                                class="mt-2 text-xs font-semibold text-blue-700 hover:text-blue-900"
                                @click="copyText(challenge.value || '')"
                            >
                                Copy response
                            </button>
                        </template>
                    </div>
                </div>
                <p
                    v-if="
                        attempt.challengeType === 'dns-01' &&
                        attempt.status === 'pending_challenge'
                    "
                    class="rounded-md border border-blue-100 bg-blue-50 p-3 text-xs text-blue-900"
                >
                    After publishing every TXT record, allow time for DNS to
                    propagate, then select
                    <strong>Verify DNS and Issue</strong>. Tech Bench verifies
                    DNS, asks ACME to validate, and checks issuance only when
                    you request it. If a record is missing or incorrect, this
                    attempt will fail; correct DNS and start a new ACME attempt.
                </p>

                <p
                    v-if="attempt.failureMessage"
                    class="mt-3 rounded-md bg-red-50 p-3 text-sm text-red-800"
                >
                    {{ attempt.failureMessage }}
                </p>
                <div class="mt-3 flex flex-wrap justify-end gap-2">
                    <button
                        v-if="
                            attempt.status === 'pending_challenge' ||
                            attempt.status === 'processing'
                        "
                        type="button"
                        class="rounded-md bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
                        @click="acmeAction(attempt.id, 'process-and-issue')"
                    >
                        {{ "Validate and Issue" }}
                    </button>
                </div>
            </div>
        </div>
        <p v-else class="text-sm text-slate-500">
            No ACME issuance attempts have been started.
        </p>
    </Card>
</template>
