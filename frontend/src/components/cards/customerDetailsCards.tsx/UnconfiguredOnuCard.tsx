import { useEffect, useState } from "react";
import { Card } from "../../UI";
import { usePermissions } from "@/src/hooks/usePermissions";
import { onuApi, type UnconfiguredOnu } from "@/src/services/apiService";
import type { TechnicalSpecs } from "@/src/types";
import { toast } from "sonner";

const relativeTimeFormatter = new Intl.RelativeTimeFormat("en", { numeric: "auto" });

const hasValue = (value: string | null | undefined) => {
    const normalizedValue = value?.trim().toUpperCase();
    return Boolean(normalizedValue && normalizedValue !== "N/A");
};

const formatTimeAgo = (value: string | null) => {
    if (!value) return "—";

    const date = new Date(value.includes("T") ? value : value.replace(" ", "T"));
    if (Number.isNaN(date.getTime())) return "Unknown time";

    const elapsedSeconds = Math.floor((Date.now() - date.getTime()) / 1000);
    if (Math.abs(elapsedSeconds) < 60) return "Just now";

    const units = [
        { seconds: 31_536_000, unit: "year" },
        { seconds: 2_592_000, unit: "month" },
        { seconds: 86_400, unit: "day" },
        { seconds: 3_600, unit: "hour" },
        { seconds: 60, unit: "minute" },
    ] as const;
    const selectedUnit = units.find(({ seconds }) => Math.abs(elapsedSeconds) >= seconds) ?? units[units.length - 1];
    const amount = Math.floor(Math.abs(elapsedSeconds) / selectedUnit.seconds);

    return relativeTimeFormatter.format(elapsedSeconds > 0 ? -amount : amount, selectedUnit.unit);
};

const formatLocation = (value: unknown): string => {
    if (value == null || value === "") return "—";
    if (typeof value === "string") {
        try {
            return formatLocation(JSON.parse(value) as unknown);
        } catch {
            return value;
        }
    }
    if (Array.isArray(value)) {
        return value.map(formatLocation).filter((part) => part !== "—").join(" · ") || "—";
    }
    if (typeof value === "object") {
        const parts = Object.entries(value).map(([key, part]) =>
            `${key.replace(/_/g, " ")}: ${formatLocation(part)}`
        );
        return parts.join(" · ") || "—";
    }
    return String(value);
};

const hasTechnicalDetails = (technicalSpecs: TechnicalSpecs) =>
    technicalSpecs.is_online ||
    hasValue(technicalSpecs.start_time) ||
    hasValue(technicalSpecs.framed_ip) ||
    hasValue(technicalSpecs.nas_ip_address) ||
    hasValue(technicalSpecs.calling_station_id) ||
    (technicalSpecs.sessions?.length ?? 0) > 0 ||
    (technicalSpecs.logs?.total ?? 0) > 0;

export const UnconfiguredOnuCard: React.FC<{ technicalSpecs: TechnicalSpecs | undefined }> = ({ technicalSpecs }) => {
    const { can } = usePermissions();
    const canViewOnus = can("view-onu");
    const shouldFetchOnus = Boolean(technicalSpecs && !hasTechnicalDetails(technicalSpecs) && canViewOnus);
    const [onus, setOnus] = useState<UnconfiguredOnu[]>([]);
    const [isLoading, setIsLoading] = useState(false);

    useEffect(() => {
        if (!shouldFetchOnus) {
            setOnus([]);
            setIsLoading(false);
            return;
        }

        let isActive = true;
        setIsLoading(true);
        onuApi.getUnconfigured()
            .then(({ onus: unconfiguredOnus }) => {
                console.log("Fetched unconfigured ONUs:", unconfiguredOnus);
                if (isActive) setOnus(unconfiguredOnus);
            })
            .catch((error) => {
                console.error("Failed to load unconfigured ONUs:", error);
                toast.error("Failed to load unconfigured ONUs.");
            })
            .finally(() => {
                if (isActive) setIsLoading(false);
            });

        return () => {
            isActive = false;
        };
    }, [shouldFetchOnus]);

    if (!shouldFetchOnus || (!isLoading && onus.length === 0)) return null;

    return (
        <Card title="Unconfigured ONU(s)" className="border-none shadow-sm rounded-[2.5rem] bg-slate-900 text-white">
            {isLoading ? (
                <p className="text-sm text-slate-300">Loading unconfigured ONUs...</p>
            ) : (
                <div className="-mx-6 overflow-x-auto">
                    <table className="w-full whitespace-nowrap text-left text-sm">
                        <thead className="border-b border-slate-700 text-[10px] uppercase tracking-widest text-slate-400">
                            <tr>
                                <th className="px-6 pb-3">Serial number</th>
                                <th className="px-6 pb-3">PON Type</th>
                                <th className="px-6 pb-3">Type</th>
                                <th className="px-6 pb-3">OLT / PON</th>
                                <th className="px-6 pb-3">Location</th>
                                <th className="px-6 pb-3">Last seen</th>
                                <th className="px-6 pb-3">Event</th>
                                <th className="px-6 pb-3 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-800">
                            {onus.map((onu) => (
                                <tr key={onu.id} className="hover:bg-slate-800/40">
                                    <td className="px-6 py-4 font-mono font-semibold">
                                        {onu.serial_number || "Unknown"}
                                    </td>
                                    <td className="px-6 py-4">
                                        {onu.pon_type?.toUpperCase() || "—"}
                                    </td>
                                    <td className="px-6 py-4">
                                        {onu.onu_type_name || "—"}
                                    </td>
                                    <td className="px-6 py-4">
                                        <p>{onu.olt_id ? `OLT ${onu.olt_id}` : "—"}</p>
                                        <p className="mt-1 text-xs text-slate-400">
                                            {[onu.board != null && `Board ${onu.board}`, onu.port != null && `Port ${onu.port}`, onu.pon_description]
                                                .filter(Boolean)
                                                .join(" · ") || "—"}
                                        </p>
                                    </td>
                                    <td className="max-w-xs whitespace-normal px-6 py-4 text-xs text-slate-300">
                                        <p>New: {formatLocation(onu.new_location)}</p>
                                        <p className="mt-1">Old: {formatLocation(onu.old_location)}</p>
                                    </td>
                                    <td className="px-6 py-4 text-slate-300">{formatTimeAgo(onu.last_seen_at)}</td>
                                    <td className="px-6 py-4 text-slate-300">{onu.event_occurred_at || "—"}</td>
                                    <td className="px-6 py-4 text-right">
                                        <button
                                            type="button"
                                            disabled
                                            title="ONU authorization is not available yet"
                                            className="rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white opacity-60"
                                        >
                                            Authorize
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Card>
    );
};