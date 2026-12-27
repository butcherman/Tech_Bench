<script setup lang="ts">
import { router, useForm } from "@inertiajs/vue3";
import { ref } from "vue";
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

const props = defineProps<{
    profile: {
        name: string;
        identifier: string;
        consumer: string;
        renewalEnabled: boolean;
        canEnableRenewal: boolean;
    } | null;
    activeCertificate: Certificate | null;
    deploymentEvents: {
        id: number;
        certificateId: number | null;
        eventType: string;
        status: string;
        message: string | null;
        createdAtLabel: string | null;
    }[];
    certificates: Certificate[];
    canDeploy: boolean;
    defaultHostname: string;
    certificateRequests: {
        id: number;
        commonName: string;
        sans: string[];
        algorithm: string;
        status: string;
        requestedAtLabel: string | null;
    }[];
    acmeEnabled: boolean;
    acmeAccount: {
        status: string;
        contactEmail: string;
        registeredAtLabel: string | null;
    } | null;
    acmeAttempts: {
        id: number;
        requestId: number;
        commonName: string | null;
        renewalCertificate: {
            id: number;
            commonName: string;
            expiresAtLabel: string | null;
        } | null;
        challengeType: string;
        status: string;
        challenges: {
            identifier: string | null;
            status: string;
            recordName: string | null;
            path: string | null;
            value: string | null;
            expiresAt: string | null;
        }[];
        failureMessage: string | null;
        expiresAtLabel: string | null;
    }[];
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

const acmeAccountForm = useForm({
    contact_email: props.acmeAccount?.contactEmail ?? "",
});
const letsEncryptForm = useForm({
    contact_email: props.acmeAccount?.contactEmail ?? "",
});

function requestLetsEncrypt() {
    letsEncryptForm.post("/administration/certificates/acme/request", {
        errorBag: "acme_setup_error",
        preserveScroll: true,
        onSuccess: () => letsEncryptForm.reset("contact_email"),
    });
}
const renewalUpdating = ref(false);

function updateRenewal(enabled: boolean) {
    renewalUpdating.value = true;
    router.post(
        "/administration/certificates/renewal",
        { enabled },
        {
            preserveScroll: true,
            onFinish: () => {
                renewalUpdating.value = false;
            },
        },
    );
}
const acmeOrderForm = useForm({ challenge_type: "dns-01" });
const acmeActionForm = useForm({});

function registerAcmeAccount() {
    acmeAccountForm.post("/administration/certificates/acme/account", {
        errorBag: "acme_account_error",
        preserveScroll: true,
        onSuccess: () => acmeAccountForm.reset(),
    });
}

function createAcmeOrder(requestId: number) {
    acmeOrderForm.clearErrors();
    acmeActionForm.clearErrors();

    acmeOrderForm.post(
        "/administration/certificates/requests/" + requestId + "/acme",
        {
            errorBag: "acme_error",
            preserveScroll: true,
        },
    );
}

function acmeAction(attemptId: number, action: "process-and-issue") {
    acmeOrderForm.clearErrors();
    acmeActionForm.clearErrors();

    acmeActionForm.post(
        "/administration/certificates/acme/attempts/" +
            attemptId +
            "/" +
            action,
        {},
    );
}

function copyText(value: string) {
    if (navigator.clipboard) {
        void navigator.clipboard.writeText(value);
    }
}

const selectedRequestId = ref<number | null>(null);
const fulfillmentForm = useForm({
    certificate: "",
    intermediate_chain: "",
    trusted_ca_bundle: "",
});

function openFulfillment(requestId: number) {
    fulfillmentForm.reset();
    fulfillmentForm.clearErrors();
    selectedRequestId.value = requestId;
}

function fulfillCsr() {
    if (selectedRequestId.value === null) return;

    fulfillmentForm.post(
        "/administration/certificates/requests/" +
            selectedRequestId.value +
            "/fulfill",
        {
            errorBag: "fulfillment_error",
            preserveScroll: true,
            onSuccess: () => {
                fulfillmentForm.reset();
                selectedRequestId.value = null;
            },
        },
    );
}

const statusLabel = (status: string) =>
    status
        .replaceAll("_", " ")
        .replace(/\b\w/g, (letter) => letter.toUpperCase());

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
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="border-b border-slate-300 pb-3">
            <h1>SSL Certificates</h1>
            <p>
                Keep the Tech Bench web interface secure. Upload a certificate,
                create a signing request, or configure Let’s Encrypt.
            </p>
        </div>

        <Card
            title="Let's Encrypt"
            sub-title="Request a trusted certificate for the Tech Bench hostname. Tech Bench handles the CSR, private key, ACME account, and domain validation."
        >
            <div
                v-if="!acmeEnabled"
                class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900"
            >
                Let's Encrypt issuance is currently disabled by the application
                administrator.
            </div>
            <form
                v-else
                class="flex flex-col gap-3"
                @submit.prevent="requestLetsEncrypt"
            >
                <p class="text-sm text-slate-600">
                    This will request a certificate for
                    <strong>{{ defaultHostname }}</strong
                    >. The hostname must resolve publicly to this server, and
                    inbound TCP port 80 must reach Tech Bench.
                </p>
                <div class="flex flex-col gap-1 sm:max-w-md">
                    <label
                        for="lets-encrypt-email"
                        class="text-sm font-medium text-slate-700"
                        >Certificate notification email</label
                    >
                    <input
                        id="lets-encrypt-email"
                        v-model="letsEncryptForm.contact_email"
                        type="email"
                        required
                        maxlength="254"
                        class="rounded-md border border-slate-300 px-3 py-2 text-sm"
                    />
                    <p
                        v-if="
                            letsEncryptForm.errors.contact_email ||
                            letsEncryptForm.errors.setup
                        "
                        class="text-xs text-red-600"
                    >
                        {{
                            letsEncryptForm.errors.contact_email ||
                            letsEncryptForm.errors.setup
                        }}
                    </p>
                </div>
                <div class="flex justify-end border-t border-slate-100 pt-3">
                    <button
                        type="submit"
                        :disabled="letsEncryptForm.processing"
                        class="rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
                    >
                        {{
                            letsEncryptForm.processing
                                ? "Starting request…"
                                : "Request Let's Encrypt Certificate"
                        }}
                    </button>
                </div>
            </form>
        </Card>

        <Card
            title="Import an existing certificate"
            sub-title="Import and validate a certificate for the configured Tech Bench hostname."
        >
            <form
                class="flex flex-col gap-4"
                @submit.prevent="importCertificate"
            >
                <div
                    v-if="profile?.canEnableRenewal"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-slate-200 p-3"
                >
                    <div>
                        <p class="font-semibold text-slate-800">
                            Automatic renewal
                        </p>
                        <p class="text-sm text-slate-600">
                            Renew active Let’s Encrypt certificates before they
                            expire. Wildcard certificates still require you to
                            update DNS TXT records when prompted.
                        </p>
                    </div>
                    <button
                        type="button"
                        :disabled="renewalUpdating"
                        class="rounded-md px-4 py-2 text-sm font-semibold disabled:opacity-60"
                        :class="
                            profile?.renewalEnabled
                                ? 'border border-slate-300 text-slate-700'
                                : 'bg-blue-600 text-white'
                        "
                        @click="updateRenewal(!profile?.renewalEnabled)"
                    >
                        {{
                            renewalUpdating
                                ? "Saving…"
                                : profile?.renewalEnabled
                                  ? "Disable renewal"
                                  : "Enable renewal"
                        }}
                    </button>
                </div>
                <div
                    v-else
                    class="rounded-md border border-slate-200 bg-slate-50 p-3 text-sm text-slate-600"
                >
                    Automatic renewal becomes available after a Let’s Encrypt
                    certificate has been issued and installed.
                </div>

                <div
                    class="rounded-md border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900"
                >
                    Importing a certificate does not install it or change the
                    certificate currently in use. After validation, the
                    certificate will appear below and can be installed
                    separately.
                </div>
            </form>
        </Card>

        <details
            class="rounded-lg border border-slate-200 bg-white px-4 py-3 shadow-sm"
        >
            <summary
                class="cursor-pointer text-sm font-semibold text-slate-700"
            >
                Advanced certificate options (manual CSR, private CA, and
                wildcard certificates)
            </summary>

            <div class="mt-3 flex flex-col gap-4">
                <Card
                    title="Certificate signing requests"
                    sub-title="Download a CSR and submit it to your certificate authority. The private key remains stored securely on this server."
                >
                    <div
                        v-if="certificateRequests.length"
                        class="overflow-x-auto"
                    >
                        <table class="w-full min-w-[680px] text-left text-sm">
                            <thead>
                                <tr
                                    class="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500"
                                >
                                    <th class="px-3 py-2 font-semibold">
                                        Common name
                                    </th>
                                    <th class="px-3 py-2 font-semibold">Key</th>
                                    <th class="px-3 py-2 font-semibold">
                                        Requested
                                    </th>
                                    <th class="px-3 py-2 font-semibold">
                                        Status
                                    </th>
                                    <th
                                        class="px-3 py-2 text-right font-semibold"
                                    >
                                        CSR
                                    </th>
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
                                            >{{
                                                statusLabel(item.status)
                                            }}</span
                                        >
                                    </td>
                                    <td class="px-3 py-3 text-right">
                                        <a
                                            :href="
                                                '/administration/certificates/requests/' +
                                                item.id +
                                                '/download'
                                            "
                                            class="font-semibold text-blue-700 hover:text-blue-900"
                                            >Download</a
                                        >
                                        <button
                                            v-if="item.status === 'pending'"
                                            type="button"
                                            class="ml-3 font-semibold text-blue-700 hover:text-blue-900"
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

                    <form
                        v-if="selectedRequestId !== null"
                        class="mt-4 flex flex-col gap-4 rounded-lg border border-slate-200 bg-slate-50 p-4"
                        @submit.prevent="fulfillCsr"
                    >
                        <div>
                            <h3 class="font-semibold text-slate-800">
                                Fulfil certificate request #{{
                                    selectedRequestId
                                }}
                            </h3>
                            <p class="text-sm text-slate-600">
                                Paste the issued server certificate and any
                                intermediate certificates returned by your CA.
                                The original private key remains securely
                                stored.
                            </p>
                        </div>
                        <div class="flex flex-col gap-1">
                            <label
                                for="issued-certificate"
                                class="text-sm font-medium text-slate-700"
                                >Issued server certificate (PEM)</label
                            >
                            <textarea
                                id="issued-certificate"
                                v-model="fulfillmentForm.certificate"
                                required
                                rows="6"
                                spellcheck="false"
                                placeholder="-----BEGIN CERTIFICATE-----"
                                class="w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-xs"
                            />
                            <p
                                v-if="fulfillmentForm.errors.certificate"
                                class="text-xs text-red-600"
                            >
                                {{ fulfillmentForm.errors.certificate }}
                            </p>
                        </div>
                        <div class="flex flex-col gap-1">
                            <label
                                for="issued-intermediates"
                                class="text-sm font-medium text-slate-700"
                                >Intermediate certificate chain
                                (optional)</label
                            >
                            <textarea
                                id="issued-intermediates"
                                v-model="fulfillmentForm.intermediate_chain"
                                rows="4"
                                spellcheck="false"
                                placeholder="-----BEGIN CERTIFICATE-----"
                                class="w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-xs"
                            />
                            <p
                                v-if="fulfillmentForm.errors.intermediate_chain"
                                class="text-xs text-red-600"
                            >
                                {{ fulfillmentForm.errors.intermediate_chain }}
                            </p>
                        </div>
                        <div class="flex flex-col gap-1">
                            <label
                                for="issued-trusted-ca"
                                class="text-sm font-medium text-slate-700"
                                >Trusted root CA bundle (optional)</label
                            >
                            <textarea
                                id="issued-trusted-ca"
                                v-model="fulfillmentForm.trusted_ca_bundle"
                                rows="4"
                                spellcheck="false"
                                placeholder="-----BEGIN CERTIFICATE-----"
                                class="w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-xs"
                            />
                            <p
                                v-if="fulfillmentForm.errors.trusted_ca_bundle"
                                class="text-xs text-red-600"
                            >
                                {{ fulfillmentForm.errors.trusted_ca_bundle }}
                            </p>
                            <p class="text-xs text-slate-500">
                                The trusted root bundle establishes trust; an
                                intermediate chain alone does not.
                            </p>
                        </div>
                        <div
                            class="flex justify-end gap-2 border-t border-slate-200 pt-3"
                        >
                            <button
                                type="button"
                                class="rounded-md border border-slate-300 px-4 py-2 text-sm"
                                @click="selectedRequestId = null"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                :disabled="fulfillmentForm.processing"
                                class="rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
                            >
                                {{
                                    fulfillmentForm.processing
                                        ? "Validating…"
                                        : "Validate issued certificate"
                                }}
                            </button>
                        </div>
                    </form>
                </Card>

                <Card
                    title="Let's Encrypt"
                    sub-title="Request a publicly trusted certificate using domain validation."
                >
                    <div
                        v-if="!acmeEnabled"
                        class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900"
                    >
                        ACME issuance is disabled. Enable it with
                        ACME_ENABLED=true in the application environment before
                        registering an account.
                    </div>
                    <template v-else>
                        <div
                            class="rounded-md border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900"
                        >
                            <p>
                                <strong>DNS-01:</strong> Create the requested
                                TXT records with your DNS provider. Tech Bench
                                checks them only when you click Verify DNS. If
                                verification fails, correct the record and start
                                a new attempt. DNS-01 supports wildcard
                                certificates.
                            </p>
                            <p class="mt-2">
                                <strong>HTTP-01:</strong> Your hostname must
                                resolve publicly to this server, and inbound TCP
                                port 80 must reach Tech Bench. The challenge
                                response is served automatically; no DNS TXT
                                record is needed. HTTP-01 does not support
                                wildcard certificates.
                            </p>
                        </div>

                        <div
                            v-if="
                                acmeOrderForm.errors.acme ||
                                acmeActionForm.errors.acme
                            "
                            role="alert"
                            class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800"
                        >
                            {{
                                acmeOrderForm.errors.acme ||
                                acmeActionForm.errors.acme
                            }}
                        </div>

                        <div
                            v-if="acmeAccount?.status === 'registered'"
                            class="rounded-md border border-slate-200 p-3"
                        >
                            <p class="font-semibold text-slate-800">
                                ACME account registered
                            </p>
                            <p class="text-sm text-slate-600">
                                {{ acmeAccount.contactEmail }}
                            </p>
                            <p class="text-xs text-slate-500">
                                Registered
                                {{
                                    acmeAccount.registeredAtLabel ||
                                    "date unavailable"
                                }}
                            </p>
                        </div>
                        <form
                            v-else
                            class="flex flex-col gap-3 rounded-md border border-slate-200 p-3"
                            @submit.prevent="registerAcmeAccount"
                        >
                            <div>
                                <p class="font-semibold text-slate-800">
                                    Register Let's Encrypt account
                                </p>
                                <p class="text-sm text-slate-600">
                                    Provide an email address for ACME account
                                    notifications.
                                </p>
                            </div>
                            <div class="flex flex-col gap-1">
                                <label
                                    for="acme-contact-email"
                                    class="text-sm font-medium text-slate-700"
                                    >Contact email</label
                                >
                                <input
                                    id="acme-contact-email"
                                    v-model="acmeAccountForm.contact_email"
                                    type="email"
                                    required
                                    maxlength="254"
                                    class="rounded-md border border-slate-300 px-3 py-2 text-sm"
                                />
                                <p
                                    v-if="acmeAccountForm.errors.contact_email"
                                    class="text-xs text-red-600"
                                >
                                    {{ acmeAccountForm.errors.contact_email }}
                                </p>
                            </div>
                            <div class="flex justify-end">
                                <button
                                    type="submit"
                                    :disabled="acmeAccountForm.processing"
                                    class="rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
                                >
                                    {{
                                        acmeAccountForm.processing
                                            ? "Registering…"
                                            : "Register account"
                                    }}
                                </button>
                            </div>
                        </form>

                        <div class="border-t border-slate-100 pt-3">
                            <h3 class="font-semibold text-slate-800">
                                Start an issuance request
                            </h3>
                            <p class="mb-3 text-sm text-slate-600">
                                Create a CSR first, then choose the validation
                                method for the ACME order.
                            </p>
                            <div
                                v-if="
                                    acmeAccount?.status === 'registered' &&
                                    certificateRequests.some(
                                        (item) => item.status === 'pending',
                                    )
                                "
                                class="mb-3 flex flex-col gap-1 sm:max-w-xs"
                            >
                                <label
                                    for="acme-challenge-type"
                                    class="text-sm font-medium text-slate-700"
                                    >Challenge type</label
                                >
                                <select
                                    id="acme-challenge-type"
                                    v-model="acmeOrderForm.challenge_type"
                                    class="rounded-md border border-slate-300 px-3 py-2 text-sm"
                                >
                                    <option value="dns-01">
                                        DNS-01 (TXT record)
                                    </option>
                                    <option value="http-01">
                                        HTTP-01 (port 80)
                                    </option>
                                </select>
                            </div>
                            <div
                                v-if="
                                    acmeAccount?.status === 'registered' &&
                                    certificateRequests.some(
                                        (item) => item.status === 'pending',
                                    )
                                "
                                class="overflow-x-auto"
                            >
                                <table
                                    class="w-full min-w-[620px] text-left text-sm"
                                >
                                    <thead>
                                        <tr
                                            class="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500"
                                        >
                                            <th class="px-3 py-2 font-semibold">
                                                Request
                                            </th>
                                            <th class="px-3 py-2 font-semibold">
                                                SANs
                                            </th>
                                            <th
                                                class="px-3 py-2 text-right font-semibold"
                                            >
                                                Action
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr
                                            v-for="item in certificateRequests.filter(
                                                (request) =>
                                                    request.status ===
                                                    'pending',
                                            )"
                                            :key="item.id"
                                            class="border-b border-slate-100 last:border-0"
                                        >
                                            <td
                                                class="px-3 py-3 font-medium text-slate-800"
                                            >
                                                {{ item.commonName }}
                                            </td>
                                            <td
                                                class="px-3 py-3 text-xs text-slate-600"
                                            >
                                                {{ item.sans.join(", ") }}
                                            </td>
                                            <td class="px-3 py-3 text-right">
                                                <button
                                                    type="button"
                                                    :disabled="
                                                        acmeOrderForm.processing
                                                    "
                                                    class="rounded-md bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
                                                    @click="
                                                        createAcmeOrder(item.id)
                                                    "
                                                >
                                                    Create
                                                    {{
                                                        acmeOrderForm.challenge_type.toUpperCase()
                                                    }}
                                                    order
                                                </button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <p
                                v-else-if="acmeAccount?.status !== 'registered'"
                                class="text-sm text-slate-500"
                            >
                                Register an ACME account before creating an
                                issuance order.
                            </p>
                            <p v-else class="text-sm text-slate-500">
                                There are no pending certificate signing
                                requests.
                            </p>
                        </div>

                        <div class="border-t border-slate-100 pt-3">
                            <h3 class="mb-3 font-semibold text-slate-800">
                                ACME issuance attempts
                            </h3>
                            <div
                                v-if="acmeAttempts.length"
                                class="flex flex-col gap-3"
                            >
                                <div
                                    v-for="attempt in acmeAttempts"
                                    :key="attempt.id"
                                    class="rounded-lg border border-slate-200 p-3"
                                >
                                    <div
                                        class="flex flex-wrap items-center justify-between gap-2"
                                    >
                                        <div>
                                            <p
                                                class="font-semibold text-slate-800"
                                            >
                                                {{
                                                    attempt.commonName ||
                                                    "Certificate request"
                                                }}
                                            </p>
                                            <p class="text-xs text-slate-500">
                                                Attempt #{{ attempt.id }} ·
                                                {{
                                                    attempt.challengeType.toUpperCase()
                                                }}<span
                                                    v-if="
                                                        attempt.expiresAtLabel
                                                    "
                                                >
                                                    · Challenge expires
                                                    {{
                                                        attempt.expiresAtLabel
                                                    }}</span
                                                >
                                            </p>
                                            <p
                                                v-if="
                                                    attempt.renewalCertificate
                                                "
                                                class="mt-1 text-xs font-medium text-amber-700"
                                            >
                                                Renewal for certificate #{{
                                                    attempt.renewalCertificate
                                                        .id
                                                }}
                                                ({{
                                                    attempt.renewalCertificate
                                                        .commonName
                                                }}) · Current certificate
                                                expires
                                                {{
                                                    attempt.renewalCertificate
                                                        .expiresAtLabel ||
                                                    "date unavailable"
                                                }}
                                            </p>
                                        </div>
                                        <span
                                            :class="[
                                                'rounded-full px-2.5 py-1 text-xs font-semibold',
                                                statusClass(attempt.status),
                                            ]"
                                            >{{
                                                statusLabel(attempt.status)
                                            }}</span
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
                                                <p
                                                    class="font-medium text-slate-800"
                                                >
                                                    {{ challenge.identifier }}
                                                </p>
                                                <span
                                                    class="text-xs text-slate-500"
                                                    >{{
                                                        statusLabel(
                                                            challenge.status,
                                                        )
                                                    }}</span
                                                >
                                            </div>
                                            <template
                                                v-if="
                                                    attempt.challengeType ===
                                                        'dns-01' &&
                                                    challenge.recordName &&
                                                    challenge.value
                                                "
                                            >
                                                <p
                                                    class="mt-2 text-xs text-slate-600"
                                                >
                                                    Publish this TXT record with
                                                    your DNS provider. If the
                                                    provider automatically
                                                    appends your domain name,
                                                    enter only the host portion
                                                    it requests.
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
                                                            {{
                                                                challenge.recordName
                                                            }}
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
                                                            {{
                                                                challenge.value
                                                            }}
                                                        </p>
                                                    </div>
                                                </div>
                                                <div
                                                    class="mt-2 flex flex-wrap gap-3"
                                                >
                                                    <button
                                                        type="button"
                                                        class="text-xs font-semibold text-blue-700 hover:text-blue-900"
                                                        @click="
                                                            copyText(
                                                                challenge.recordName ||
                                                                    '',
                                                            )
                                                        "
                                                    >
                                                        Copy record name
                                                    </button>
                                                    <button
                                                        type="button"
                                                        class="text-xs font-semibold text-blue-700 hover:text-blue-900"
                                                        @click="
                                                            copyText(
                                                                challenge.value ||
                                                                    '',
                                                            )
                                                        "
                                                    >
                                                        Copy TXT value
                                                    </button>
                                                </div>
                                            </template>
                                            <template
                                                v-else-if="
                                                    attempt.challengeType ===
                                                        'http-01' &&
                                                    challenge.path &&
                                                    challenge.value
                                                "
                                            >
                                                <p
                                                    class="mt-2 text-xs text-slate-500"
                                                >
                                                    Tech Bench serves this
                                                    response at the following
                                                    HTTP URL:
                                                </p>
                                                <p
                                                    class="mt-1 break-all font-mono text-xs text-slate-800"
                                                >
                                                    http://{{
                                                        challenge.identifier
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
                                                    @click="
                                                        copyText(
                                                            challenge.value ||
                                                                '',
                                                        )
                                                    "
                                                >
                                                    Copy response
                                                </button>
                                            </template>
                                        </div>
                                    </div>
                                    <p
                                        v-if="
                                            attempt.challengeType ===
                                                'dns-01' &&
                                            attempt.status ===
                                                'pending_challenge'
                                        "
                                        class="rounded-md border border-blue-100 bg-blue-50 p-3 text-xs text-blue-900"
                                    >
                                        After publishing every TXT record, allow
                                        time for DNS to propagate, then select
                                        <strong>Verify DNS and Issue</strong>.
                                        Tech Bench verifies DNS, asks ACME to
                                        validate, and checks issuance only when
                                        you request it. If a record is missing
                                        or incorrect, this attempt will fail;
                                        correct DNS and start a new ACME
                                        attempt.
                                    </p>

                                    <p
                                        v-if="attempt.failureMessage"
                                        class="mt-3 rounded-md bg-red-50 p-3 text-sm text-red-800"
                                    >
                                        {{ attempt.failureMessage }}
                                    </p>
                                    <div
                                        class="mt-3 flex flex-wrap justify-end gap-2"
                                    >
                                        <button
                                            v-if="
                                                attempt.status ===
                                                    'pending_challenge' ||
                                                attempt.status === 'processing'
                                            "
                                            type="button"
                                            :disabled="
                                                acmeActionForm.processing
                                            "
                                            class="rounded-md bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
                                            @click="
                                                acmeAction(
                                                    attempt.id,
                                                    'process-and-issue',
                                                )
                                            "
                                        >
                                            {{
                                                acmeActionForm.processing
                                                    ? "Working…"
                                                    : attempt.status ===
                                                        "processing"
                                                      ? "Check issuance"
                                                      : attempt.challengeType ===
                                                          "dns-01"
                                                        ? "Verify DNS and Issue"
                                                        : "Validate and Issue"
                                            }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <p v-else class="text-sm text-slate-500">
                                No ACME issuance attempts have been started.
                            </p>
                        </div>
                    </template>
                </Card>
            </div>
        </details>
    </div>
</template>
