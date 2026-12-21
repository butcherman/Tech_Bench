export const useCertificateHelper = () => {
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

    const statusLabel = (status: string) =>
        status
            .replaceAll("_", " ")
            .replace(/\b\w/g, (letter) => letter.toUpperCase());

    const sourceLabels: Record<string, string> = {
        manual: "Manual upload",
        internal_ca: "Internal CA",
        lets_encrypt: "Let's Encrypt",
        csr: "CSR request",
    };

    const sourceLabel = (source: string) =>
        sourceLabels[source] ?? statusLabel(source);

    return {
        statusClass,
        statusLabel,
        sourceLabel,
    };
};
