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

// type CertificateProfile = {
//     name: string;
//     identifier: string;
//     consumer: string;
//     renewalEnabled: boolean;
//     canEnableRenewal: boolean;
// };

// type CertUploadOption = {
//     label: string;
//     value: CertUploadValue;
// };

// type CertUploadValue = "csr" | "upload" | "acme";

// type AcmeAccount = {
//         status: string;
//         contactEmail: string;
//         registeredAtLabel: string | null;
//     }

// type AcmeAttempt = {
//         id: number;
//         requestId: number;
//         commonName: string | null;
//         renewalCertificate: {
//             id: number;
//             commonName: string;
//             expiresAtLabel: string | null;
//         } | null;
//         challengeType: string;
//         status: string;
//         challenges: {
//             identifier: string | null;
//             status: string;
//             recordName: string | null;
//             path: string | null;
//             value: string | null;
//             expiresAt: string | null;
//         }[];
//         failureMessage: string | null;
//         expiresAtLabel: string | null;
//     }
