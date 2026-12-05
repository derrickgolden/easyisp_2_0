import React, { useCallback, useEffect, useState } from 'react';
import { onuApi, type OnuListItem, type OnuListResponse } from '../services/apiService';

export const OnuManagementPage: React.FC = () => {
  const [onus, setOnus] = useState<OnuListItem[]>([]);
  const [provider, setProvider] = useState<OnuListResponse['provider'] | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const loadOnus = useCallback(async () => {
    setIsLoading(true);
    setError(null);

    try {
      const result = await onuApi.getAll();
      setProvider(result.provider);
      setOnus(result.onus);
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : 'Failed to load ONUs.');
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadOnus();
  }, [loadOnus]);

  return (
    <section className="space-y-6 p-4 sm:p-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-gray-900 dark:text-white">ONU Management</h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            ONUs configured with your selected gateway provider.
          </p>
        </div>
        <button
          type="button"
          onClick={() => void loadOnus()}
          disabled={isLoading}
          className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
        >
          {isLoading ? 'Loading...' : 'Refresh'}
        </button>
      </div>

      {error && (
        <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
          <p>{error}</p>
          <button type="button" onClick={() => void loadOnus()} className="mt-2 font-semibold underline">
            Try again
          </button>
        </div>
      )}

      {!error && isLoading && (
        <div role="status" className="rounded-xl border border-gray-200 bg-white p-8 text-center text-sm text-gray-500 dark:border-slate-700 dark:bg-slate-900 dark:text-gray-400">
          Loading ONUs...
        </div>
      )}

      {!error && !isLoading && onus.length === 0 && (
        <div className="rounded-xl border border-gray-200 bg-white p-8 text-center dark:border-slate-700 dark:bg-slate-900">
          <p className="font-semibold text-gray-700 dark:text-gray-200">
            {provider === 'easytech' ? 'ONU listing is not available for EasyTech yet.' : 'No ONUs found.'}
          </p>
          {provider === 'smartolt' && (
            <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
              Check the SmartOLT account or refresh to try again.
            </p>
          )}
        </div>
      )}

      {!error && !isLoading && onus.length > 0 && (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {onus.map((onu) => {
            const isOnline = onu.status?.toLowerCase() === 'online';
            const isOffline = onu.status?.toLowerCase() === 'offline';
            const statusBadge = isOnline
              ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-400/10 dark:text-emerald-300 dark:ring-emerald-400/20'
              : isOffline
                ? 'bg-rose-50 text-rose-700 ring-rose-600/20 dark:bg-rose-400/10 dark:text-rose-300 dark:ring-rose-400/20'
                : 'bg-slate-100 text-slate-600 ring-slate-500/20 dark:bg-slate-800 dark:text-slate-300 dark:ring-slate-400/20';
            const location = [
              onu.olt_id ? `OLT ${onu.olt_id}` : null,
              onu.board ? `Board ${onu.board}` : null,
              onu.port ? `Port ${onu.port}` : null,
              onu.onu_number ? `ONU ${onu.onu_number}` : null,
            ].filter(Boolean).join(' · ');
            const hasDetails = Boolean(
              onu.external_id
              || onu.zone_id
              || onu.address
              || onu.contact
              || onu.odb_id
              || onu.last_status_change
            );

            return (
              <article
                key={onu.id}
                className="group relative overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm transition duration-200 hover:-translate-y-0.5 hover:border-blue-200 hover:shadow-lg dark:border-slate-800 dark:bg-slate-900 dark:hover:border-blue-900"
              >
                <div className="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-blue-600 via-cyan-400 to-emerald-400" />
                <div className="p-5 sm:p-6">
                  <div className="flex items-start justify-between gap-3">
                    <div className="flex min-w-0 items-center gap-3">
                      <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-blue-600 to-cyan-500 text-xs font-black tracking-wide text-white shadow-md shadow-blue-500/20">
                        ONU
                      </div>
                      <div className="min-w-0">
                        <p className="text-[11px] font-bold uppercase tracking-[0.16em] text-blue-600 dark:text-blue-400">
                          Optical network unit
                        </p>
                        <h2 className="truncate text-lg font-bold text-slate-900 dark:text-white">{onu.name}</h2>
                        {onu.serial_number && (
                          <p className="truncate text-xs font-medium text-slate-500 dark:text-slate-400">
                            SN: {onu.serial_number}
                          </p>
                        )}
                      </div>
                    </div>
                    <span className={`shrink-0 rounded-full px-2.5 py-1 text-[11px] font-bold capitalize ring-1 ring-inset ${statusBadge}`}>
                      {onu.status || 'Unknown'}
                    </span>
                  </div>

                  {location && (
                    <div className="mt-5 rounded-xl bg-blue-50/70 px-3 py-3 dark:bg-blue-400/5">
                      <p className="text-[11px] font-semibold uppercase tracking-wide text-blue-700 dark:text-blue-300">
                        Connection point
                      </p>
                      <p className="mt-1 break-words text-sm font-bold text-slate-800 dark:text-slate-100">{location}</p>
                    </div>
                  )}

                  {hasDetails && (
                    <dl className={`${location ? 'mt-4 border-t border-slate-100 pt-4 dark:border-slate-800' : 'mt-5'} grid grid-cols-2 gap-x-3 gap-y-4`}>
                      {onu.external_id && (
                        <div className="min-w-0">
                          <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">External ID</dt>
                          <dd className="mt-1 break-words text-sm font-semibold text-slate-800 dark:text-slate-100">{onu.external_id}</dd>
                        </div>
                      )}
                      {onu.zone_id && (
                        <div className="min-w-0">
                          <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Zone ID</dt>
                          <dd className="mt-1 text-sm font-semibold text-slate-800 dark:text-slate-100">{onu.zone_id}</dd>
                        </div>
                      )}
                      {onu.address && (
                        <div className="min-w-0">
                          <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Address</dt>
                          <dd className="mt-1 break-words text-sm font-semibold text-slate-800 dark:text-slate-100">{onu.address}</dd>
                        </div>
                      )}
                      {onu.contact && (
                        <div className="min-w-0">
                          <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Contact</dt>
                          <dd className="mt-1 break-words text-sm font-semibold text-slate-800 dark:text-slate-100">{onu.contact}</dd>
                        </div>
                      )}
                      {onu.odb_id && (
                        <div className="min-w-0">
                          <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">ODB ID</dt>
                          <dd className="mt-1 break-words text-sm font-semibold text-slate-800 dark:text-slate-100">{onu.odb_id}</dd>
                        </div>
                      )}
                      {onu.last_status_change && (
                        <div className="col-span-2 min-w-0">
                          <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Last status change</dt>
                          <dd className="mt-1 break-words text-sm font-semibold text-slate-800 dark:text-slate-100">{onu.last_status_change}</dd>
                        </div>
                      )}
                    </dl>
                  )}
                </div>
              </article>
            );
          })}
        </div>
      )}
    </section>
  );
};
