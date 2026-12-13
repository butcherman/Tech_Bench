<script setup lang="ts">
import { router, useForm } from "@inertiajs/vue3";
import AppLayout from "@/layouts/AppLayout.vue";
import Card from "@/core/components/Card.vue";

defineOptions({ layout: AppLayout });

type Certificate = {
    id: number;
    commonName: string;
    issuer: string | null;
    source: string;
    status: string;
    fingerprint: string | null;
    expiresAtLabel: string | null;
    activatedAtLabel: string | null;
    deployable: boolean;
};

defineProps<{
    profile: { name: string; identifier: string; consumer: string } | null;
    activeCertificate: Certificate | null;
    certificates: Certificate[];
    canDeploy: boolean;
}>();

const importForm = useForm({
    source: "manual",
    certificate: "",
    private_key: "",
    intermediate_chain: "",
    trusted_ca_bundle: "",
});

function importCertificate() {
    importForm.post("/administration/certificates/import", {
        errorBag: "form_error",
        preserveScroll: true,
        onSuccess: () => importForm.reset(),
    });
}

const statusLabel = (status: string) =>
    status.replaceAll("_", " ").replace(/\b\w/g, (letter) => letter.toUpperCase());

const sourceLabels: Record<string, string> = {
    manual: "Manual upload",
    internal_ca: "Internal CA",
    lets_encrypt: "Let's Encrypt",
    csr: "CSR request",
};

const sourceLabel = (source: string) => sourceLabels[source] ?? statusLabel(source);

const statusClasses: Record<string, string> = {
    active: "bg-green-100 text-green-800",
    valid: "bg-blue-100 text-blue-800",
    expired: "bg-red-100 text-red-800",
    failed: "bg-red-100 text-red-800",
    pending: "bg-amber-100 text-amber-800",
    superseded: "bg-slate-100 text-slate-600",
    revoked: "bg-slate-100 text-slate-600",
};

const statusClass = (status: string) =>
    statusClasses[status] ?? "bg-slate-100 text-slate-600";

function deploy(certificate: Certificate) {
    const message = "Install the certificate for " + certificate.commonName
        + "? This will replace the currently active web certificate.";

    if (!certificate.deployable || !confirm(message)) {
        return;
    }

    router.post(
        "/administration/certificates/" + certificate.id + "/deploy",
        {},
        { preserveScroll: true },
    );
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="border-b border-slate-300 pb-3">
            <h1>SSL Certificates</h1>
            <p>Manage the certificate used by the Tech Bench web interface.</p>
        </div>

        <Card title="Managed certificate">
            <template v-if="profile">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p class="font-semibold text-slate-800">{{ profile.name }}</p>
                        <p class="text-sm text-slate-500">
                            {{ profile.identifier }} · {{ profile.consumer }}
                        </p>
                    </div>
                    <span class="rounded-full bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-700">
                        Managed target
                    </span>
                </div>
            </template>
            <p v-else class="text-sm text-amber-800">
                The Tech Bench web certificate profile has not been initialized.
                Run the application database seeders before managing certificates.
            </p>
        </Card>

        <Card title="Currently installed certificate">
            <template v-if="activeCertificate">
                <div class="flex flex-col gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-lg font-semibold text-slate-800">{{ activeCertificate.commonName }}</h2>
                        <span :class="['rounded-full px-2.5 py-1 text-xs font-semibold', statusClass(activeCertificate.status)]">
                            {{ statusLabel(activeCertificate.status) }}
                        </span>
                    </div>
                    <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="text-slate-500">Issuer</dt>
                            <dd class="font-medium text-slate-800">{{ activeCertificate.issuer || "Not available" }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Expires</dt>
                            <dd class="font-medium text-slate-800">{{ activeCertificate.expiresAtLabel || "Not available" }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Installed</dt>
                            <dd class="font-medium text-slate-800">{{ activeCertificate.activatedAtLabel || "Not available" }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Source</dt>
                            <dd class="font-medium text-slate-800">{{ sourceLabel(activeCertificate.source) }}</dd>
                        </div>
                    </dl>
                    <div v-if="activeCertificate.fingerprint" class="border-t border-slate-100 pt-3">
                        <p class="text-xs text-slate-500">SHA-256 fingerprint</p>
                        <p class="break-all font-mono text-xs text-slate-700">{{ activeCertificate.fingerprint }}</p>
                    </div>
                </div>
            </template>
            <p v-else class="text-sm text-slate-600">
                No certificate is currently recorded as active. The web server may still be using its initial self-signed certificate.
            </p>
        </Card>

        <Card title="Import a certificate" sub-title="Import and validate a certificate for the configured Tech Bench hostname.">
            <form class="flex flex-col gap-4" @submit.prevent="importCertificate">
                <div class="rounded-md border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900">
                    Importing a certificate does not install it or change the certificate currently in use.
                    After validation, the certificate will appear below and can be installed separately.
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-1">
                        <label for="certificate-source" class="text-sm font-medium text-slate-700">Certificate source</label>
                        <select
                            id="certificate-source"
                            v-model="importForm.source"
                            class="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm"
                        >
                            <option value="manual">Manual certificate</option>
                            <option value="internal_ca">Internal / private CA</option>
                        </select>
                        <p v-if="importForm.errors.source" class="text-xs text-red-600">{{ importForm.errors.source }}</p>
                    </div>
                </div>

                <div class="flex flex-col gap-1">
                    <label for="certificate-pem" class="text-sm font-medium text-slate-700">Server certificate (PEM)</label>
                    <textarea
                        id="certificate-pem"
                        v-model="importForm.certificate"
                        rows="6"
                        required
                        spellcheck="false"
                        placeholder="-----BEGIN CERTIFICATE-----"
                        class="w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-xs focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500"
                    />
                    <p v-if="importForm.errors.certificate" class="text-xs text-red-600">{{ importForm.errors.certificate }}</p>
                </div>

                <div class="flex flex-col gap-1">
                    <label for="certificate-private-key" class="text-sm font-medium text-slate-700">Private key (PEM)</label>
                    <textarea
                        id="certificate-private-key"
                        v-model="importForm.private_key"
                        rows="6"
                        required
                        spellcheck="false"
                        placeholder="-----BEGIN PRIVATE KEY-----"
                        autocomplete="off"
                        class="w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-xs focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500"
                    />
                    <p v-if="importForm.errors.private_key" class="text-xs text-red-600">{{ importForm.errors.private_key }}</p>
                    <p class="text-xs text-slate-500">The private key is encrypted for secure storage and is never displayed again after submission.</p>
                </div>

                <div class="flex flex-col gap-1">
                    <label for="certificate-intermediate-chain" class="text-sm font-medium text-slate-700">Intermediate certificate chain (optional)</label>
                    <textarea
                        id="certificate-intermediate-chain"
                        v-model="importForm.intermediate_chain"
                        rows="4"
                        spellcheck="false"
                        placeholder="-----BEGIN CERTIFICATE-----"
                        class="w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-xs focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500"
                    />
                    <p v-if="importForm.errors.intermediate_chain" class="text-xs text-red-600">{{ importForm.errors.intermediate_chain }}</p>
                </div>

                <div class="flex flex-col gap-1">
                    <label for="certificate-trusted-ca" class="text-sm font-medium text-slate-700">Trusted root CA bundle (optional)</label>
                    <textarea
                        id="certificate-trusted-ca"
                        v-model="importForm.trusted_ca_bundle"
                        rows="4"
                        spellcheck="false"
                        placeholder="-----BEGIN CERTIFICATE-----"
                        class="w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-xs focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500"
                    />
                    <p v-if="importForm.errors.trusted_ca_bundle" class="text-xs text-red-600">{{ importForm.errors.trusted_ca_bundle }}</p>
                    <p class="text-xs text-slate-500">
                        The intermediate chain and trusted root bundle serve different purposes.
                        Supplying an intermediate certificate does not make its root CA trusted.
                    </p>
                </div>

                <div class="flex justify-end border-t border-slate-100 pt-3">
                    <button
                        type="submit"
                        :disabled="importForm.processing"
                        class="rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        {{ importForm.processing ? "Validating…" : "Validate and import" }}
                    </button>
                </div>
            </form>
        </Card>

        <Card title="Available certificates" sub-title="Validated certificates can be installed on the Tech Bench web server.">
            <div v-if="certificates.length" class="overflow-x-auto">
                <table class="w-full min-w-[760px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500">
                            <th class="px-3 py-2 font-semibold">Certificate</th>
                            <th class="px-3 py-2 font-semibold">Source</th>
                            <th class="px-3 py-2 font-semibold">Expires</th>
                            <th class="px-3 py-2 font-semibold">Status</th>
                            <th class="px-3 py-2 text-right font-semibold">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="certificate in certificates" :key="certificate.id" class="border-b border-slate-100 last:border-0">
                            <td class="px-3 py-3">
                                <p class="font-medium text-slate-800">{{ certificate.commonName }}</p>
                                <p v-if="certificate.issuer" class="text-xs text-slate-500">{{ certificate.issuer }}</p>
                            </td>
                            <td class="px-3 py-3 text-slate-600">{{ sourceLabel(certificate.source) }}</td>
                            <td class="px-3 py-3 text-slate-600">{{ certificate.expiresAtLabel || "—" }}</td>
                            <td class="px-3 py-3">
                                <span :class="['rounded-full px-2.5 py-1 text-xs font-semibold', statusClass(certificate.status)]">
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
            <p v-else class="text-sm text-slate-600">No certificates have been imported or issued yet.</p>
        </Card>
    </div>
</template>
