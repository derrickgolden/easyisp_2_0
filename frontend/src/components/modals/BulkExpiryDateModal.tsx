import React, { useEffect, useMemo, useState } from "react";
import { toast } from "sonner";
import { customersApi } from "../../services/apiService";
import { confirmAction } from "../../utils/alerts";
import { Modal } from "../UI";
import { BulkExpiryDateModalProps } from "../types";

export const BulkExpiryDateModal: React.FC<BulkExpiryDateModalProps> = ({
  isBulkExpiryDateOpen,
  setIsBulkExpiryDateOpen,
  filteredCustomers,
  totalCustomers = 0,
  activeFilters = {},
  packages = [],
  sites = [],
  onSuccess,
}) => {
  const [hoursToAdd, setHoursToAdd] = useState("");
  const [isUpdating, setIsUpdating] = useState(false);

  const customersWithExpiry = useMemo(
    () =>
      filteredCustomers.filter((customer) => {
        const expiryTime = Date.parse(customer?.expiryDate);
        return customer?.id != null && Number.isFinite(expiryTime);
      }),
    [filteredCustomers],
  );

  useEffect(() => {
    if (!isBulkExpiryDateOpen) {
      setHoursToAdd("");
    }
  }, [isBulkExpiryDateOpen]);

  const handleBulkExpiryUpdate = async (event: React.FormEvent) => {
    event.preventDefault();

    const hours = Number(hoursToAdd);
    if (!Number.isInteger(hours) || hours <= 0) {
      toast.error("Enter a whole number of hours greater than zero");
      return;
    }

    if (customersWithExpiry.length === 0) {
      toast.error("No filtered customers have a valid expiry date to update");
      return;
    }

    const skippedCount = filteredCustomers.length - customersWithExpiry.length;
    const confirmation = await confirmAction(
      "Update filtered customer expiry dates?",
      `Add ${hours} hour${hours === 1 ? "" : "s"} to the current expiry date of ${customersWithExpiry.length} filtered customer${customersWithExpiry.length === 1 ? "" : "s"}?${skippedCount > 0 ? ` ${skippedCount} customer${skippedCount === 1 ? "" : "s"} without a valid expiry date will be skipped.` : ""}`,
      {
        confirmButtonText: "Update Expiry Dates",
        confirmButtonColor: "#2563eb",
        cancelButtonText: "Cancel",
        icon: "question",
      },
    );

    if (!confirmation.isConfirmed) return;

    setIsUpdating(true);
    try {
      const result = await customersApi.bulkUpdateExpiry(
        customersWithExpiry.map((customer) => String(customer.id)),
        hours,
      );
      const updatedCount = result.updated_count ?? 0;
      const totalSkippedCount = skippedCount + (result.skipped_count ?? 0);

      if (updatedCount > 0) {
        await onSuccess?.();
      }

      if (updatedCount === 0) {
        toast.error("No selected customers had a valid current expiry date to update");
      } else {
        toast.success(
          `Updated expiry dates for ${updatedCount} customer${updatedCount === 1 ? "" : "s"}${totalSkippedCount > 0 ? `; skipped ${totalSkippedCount} without a valid expiry date` : ""}.`,
        );
      }

      setIsBulkExpiryDateOpen(false);
    } catch (error: any) {
      console.error("Bulk expiry update failed:", error);
      const errorMessage =
        error?.response?.data?.message ||
        error?.response?.data?.errors?.hours?.[0] ||
        error?.message ||
        "Unknown error occurred";
      toast.error(`Failed to update customer expiry dates: ${errorMessage}`);
    } finally {
      setIsUpdating(false);
    }
  };

  const displayedFilters: { label: string; value: string }[] = [];
  if (activeFilters.searchTerm) {
    displayedFilters.push({ label: "Search", value: activeFilters.searchTerm });
  }
  if (activeFilters.statusFilter) {
    displayedFilters.push({ label: "Status", value: activeFilters.statusFilter });
  }
  if (activeFilters.packageFilter) {
    const selectedPackage = packages.find(
      (pkg) => String(pkg.id) === activeFilters.packageFilter,
    );
    displayedFilters.push({
      label: "Package",
      value: selectedPackage?.name || activeFilters.packageFilter,
    });
  }
  if (activeFilters.siteFilter) {
    const selectedSite = sites.find(
      (site) => String(site.id) === activeFilters.siteFilter,
    );
    displayedFilters.push({
      label: "Site",
      value: selectedSite?.name || activeFilters.siteFilter,
    });
  }
  if (activeFilters.locationFilter) {
    displayedFilters.push({ label: "Location", value: activeFilters.locationFilter });
  }
  if (activeFilters.apartmentFilter) {
    displayedFilters.push({ label: "Apartment", value: activeFilters.apartmentFilter });
  }
  if (activeFilters.houseNoFilter) {
    displayedFilters.push({ label: "House No", value: activeFilters.houseNoFilter });
  }
  if (activeFilters.connectivityFilter && activeFilters.connectivityFilter !== "all") {
    displayedFilters.push({
      label: "Connectivity",
      value: activeFilters.connectivityFilter,
    });
  }

  return (
    <Modal
      isOpen={isBulkExpiryDateOpen}
      onClose={() => {
        if (!isUpdating) setIsBulkExpiryDateOpen(false);
      }}
      title="Bulk Expiry Date Update"
      maxWidth="max-w-2xl"
    >
      <form onSubmit={handleBulkExpiryUpdate} className="space-y-6">
        <div className="space-y-4 rounded-2xl border border-blue-100 bg-blue-50/50 p-4 dark:border-blue-800/50 dark:bg-blue-900/10">
          <div className="flex items-center justify-between gap-3">
            <label className="ml-1 text-[10px] font-black uppercase tracking-widest text-blue-600 dark:text-blue-400">
              Targeting Filters
            </label>
            <span className="rounded-full bg-blue-600 px-2 py-0.5 text-[10px] font-bold text-white">
              Targeting: {filteredCustomers.length} of {totalCustomers} Customers
            </span>
          </div>

          <div className="flex items-start gap-2 rounded-lg bg-blue-100/50 p-3 dark:bg-blue-900/20">
            <svg
              className="mt-0.5 h-4 w-4 flex-shrink-0 text-blue-600 dark:text-blue-400"
              fill="none"
              viewBox="0 0 24 24"
              stroke="currentColor"
              aria-hidden="true"
            >
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                strokeWidth={2}
                d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"
              />
            </svg>
            <div className="text-[11px] text-blue-700 dark:text-blue-300">
              <p className="font-bold">Only filtered customers will be updated</p>
              <p className="mt-0.5 text-blue-600 dark:text-blue-400">
                The hours are added to each customer&apos;s current expiry date, not to the current time.
                Customers without a valid expiry date are skipped.
              </p>
            </div>
          </div>

          {displayedFilters.length > 0 ? (
            <div className="space-y-2">
              <p className="ml-1 text-[9px] font-bold uppercase text-gray-500 dark:text-gray-400">
                Active Filters:
              </p>
              <div className="flex flex-wrap gap-2">
                {displayedFilters.map((filter) => (
                  <div
                    key={filter.label}
                    className="inline-flex items-center gap-1.5 rounded-lg border border-blue-200 bg-white px-2.5 py-1 dark:border-blue-800 dark:bg-slate-800"
                  >
                    <span className="text-[9px] font-bold uppercase text-gray-400">
                      {filter.label}:
                    </span>
                    <span className="text-[10px] font-bold text-blue-600 dark:text-blue-400">
                      {filter.value}
                    </span>
                  </div>
                ))}
              </div>
            </div>
          ) : (
            <p className="py-2 text-center text-[10px] font-bold text-gray-400">
              No filters applied - targeting all customers
            </p>
          )}
        </div>

        <div className="space-y-2">
          <label
            htmlFor="bulk-expiry-hours"
            className="ml-1 text-[10px] font-black uppercase tracking-widest text-gray-400"
          >
            Hours to add to current expiry
          </label>
          <div className="flex items-center gap-3">
            <input
              id="bulk-expiry-hours"
              type="number"
              min="1"
              step="1"
              required
              value={hoursToAdd}
              onChange={(event) => setHoursToAdd(event.target.value)}
              disabled={isUpdating}
              placeholder="e.g. 24"
              className="w-full rounded-xl border border-gray-200 bg-gray-50 p-4 font-bold text-gray-900 focus:ring-2 focus:ring-blue-500 dark:border-slate-700 dark:bg-slate-800 dark:text-white"
            />
            <span className="font-bold text-gray-500 dark:text-gray-400">hours</span>
          </div>
          <p className="px-1 text-xs text-gray-500 dark:text-gray-400">
            Eligible customers: {customersWithExpiry.length}
          </p>
        </div>

        <div className="flex justify-end gap-3 border-t border-gray-100 pt-4 dark:border-slate-800">
          <button
            type="button"
            onClick={() => setIsBulkExpiryDateOpen(false)}
            disabled={isUpdating}
            className="rounded-xl bg-gray-100 px-6 py-2.5 text-sm font-bold text-gray-600 transition-all hover:bg-gray-200 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-slate-800 dark:text-gray-400"
          >
            Discard
          </button>
          <button
            type="submit"
            disabled={isUpdating || customersWithExpiry.length === 0}
            className="flex items-center gap-2 rounded-xl bg-blue-600 px-8 py-2.5 text-sm font-black text-white shadow-xl shadow-blue-500/30 transition-all hover:bg-blue-700 active:scale-95 disabled:scale-100 disabled:cursor-not-allowed disabled:opacity-50"
          >
            {isUpdating ? (
              <>
                <svg
                  className="h-4 w-4 animate-spin"
                  xmlns="http://www.w3.org/2000/svg"
                  fill="none"
                  viewBox="0 0 24 24"
                  aria-hidden="true"
                >
                  <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                  <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                </svg>
                Updating...
              </>
            ) : (
              "Update Expiry Dates"
            )}
          </button>
        </div>
      </form>
    </Modal>
  );
};
