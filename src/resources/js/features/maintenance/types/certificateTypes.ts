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
