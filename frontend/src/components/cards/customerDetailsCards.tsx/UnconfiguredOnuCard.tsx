import { useEffect, useState } from "react";
import { Card } from "../../UI";
import { usePermissions } from "@/src/hooks/usePermissions";
import { onuApi, type UnconfiguredOnu } from "@/src/services/apiService";
import type { TechnicalSpecs } from "@/src/types";
import { toast } from "sonner";

const hasValue = (value: string | null | undefined) => {
    const normalizedValue = value?.trim().toUpperCase();
    return Boolean(normalizedValue && normalizedValue !== "N/A");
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
            <div className="space-y-3">
                {isLoading ? (
                    <p className="text-sm text-slate-300">Loading unconfigured ONUs...</p>
                ) : (
                    onus.map((onu) => (
                        <div key={onu.id} className="rounded-xl border border-slate-700 p-3">
                            <p className="font-bold">{onu.serial_number || "Unknown serial number"}</p>
                            <p className="mt-1 text-xs text-slate-300">
                                {[onu.onu_number && `ONU ${onu.onu_number}`, onu.olt_id && `OLT ${onu.olt_id}`, onu.pon_description]
                                    .filter(Boolean)
                                    .join(" · ") || "No additional details"}
                            </p>
                        </div>
                    ))
                )}
            </div>
        </Card>
    );
};