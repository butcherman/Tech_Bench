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

type CertificateProfile = {
    name: string;
    identifier: string;
    consumer: string;
    renewalEnabled: boolean;
    canEnableRenewal: boolean;
};

type CertUploadOption = {
    label: string;
    value: CertUploadValue;
};

type CertUploadValue = "csr" | "upload" | "acme";
