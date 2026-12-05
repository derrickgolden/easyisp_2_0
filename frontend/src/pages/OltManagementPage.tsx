import React, { useCallback, useEffect, useState } from 'react';
import { oltApi, type OltListItem, type OltListResponse } from '../services/apiService';

export const OltManagementPage: React.FC = () => {
  const [olts, setOlts] = useState<OltListItem[]>([]);
  const [provider, setProvider] = useState<OltListResponse['provider'] | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const loadOlts = useCallback(async () => {
    setIsLoading(true);
    setError(null);

    try {
      const result = await oltApi.getAll();
      setProvider(result.provider);
      setOlts(result.olts);
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : 'Failed to load OLTs.');
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadOlts();
  }, [loadOlts]);

  return (
    <section className="space-y-6 p-4 sm:p-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-gray-900 dark:text-white">OLT Management</h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            OLTs configured with your selected gateway provider.
          </p>
        </div>
        <button
          type="button"
          onClick={() => void loadOlts()}
          disabled={isLoading}
          className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
        >
          {isLoading ? 'Loading...' : 'Refresh'}
        </button>
      </div>

      {error && (
        <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
          <p>{error}</p>
          <button type="button" onClick={() => void loadOlts()} className="mt-2 font-semibold underline">
            Try again
          </button>
        </div>
      )}

      {!error && isLoading && (
        <div role="status" className="rounded-xl border border-gray-200 bg-white p-8 text-center text-sm text-gray-500 dark:border-slate-700 dark:bg-slate-900 dark:text-gray-400">
          Loading OLTs...
        </div>
      )}

      {!error && !isLoading && olts.length === 0 && (
        <div className="rounded-xl border border-gray-200 bg-white p-8 text-center dark:border-slate-700 dark:bg-slate-900">
          <p className="font-semibold text-gray-700 dark:text-gray-200">
            {provider === 'easytech' ? 'OLT listing is not available for EasyTech yet.' : 'No OLTs found.'}
          </p>
          {provider === 'smartolt' && (
            <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
              Check the SmartOLT account or refresh to try again.
            </p>
          )}
        </div>
      )}

      {!error && !isLoading && olts.length > 0 && (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {olts.map((olt) => {
            const isActive = olt.status === 'active';
            const isExpired = olt.status === 'expired';
            const isOnBattery = olt.power_state === 'on_battery';
            const isPowerNormal = olt.power_state === 'normal';
            const subscriptionBadge = isActive
              ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-400/10 dark:text-emerald-300 dark:ring-emerald-400/20'
              : isExpired
                ? 'bg-rose-50 text-rose-700 ring-rose-600/20 dark:bg-rose-400/10 dark:text-rose-300 dark:ring-rose-400/20'
                : 'bg-slate-100 text-slate-600 ring-slate-500/20 dark:bg-slate-800 dark:text-slate-300 dark:ring-slate-400/20';
            const powerBadge = isPowerNormal
              ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-400/10 dark:text-emerald-300'
              : isOnBattery
                ? 'bg-amber-50 text-amber-700 dark:bg-amber-400/10 dark:text-amber-300'
                : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300';

            return (
              <article
                key={olt.id}
                className="group relative overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm transition duration-200 hover:-translate-y-0.5 hover:border-blue-200 hover:shadow-lg dark:border-slate-800 dark:bg-slate-900 dark:hover:border-blue-900"
              >
                <div className="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-blue-600 via-cyan-400 to-emerald-400" />
                <div className="p-5 sm:p-6">
                  <div className="flex items-start justify-between gap-3">
                    <div className="flex min-w-0 items-center gap-3">
                      <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-blue-600 to-cyan-500 text-xs font-black tracking-wide text-white shadow-md shadow-blue-500/20">
                        OLT
                      </div>
                      <div className="min-w-0">
                        <p className="text-[11px] font-bold uppercase tracking-[0.16em] text-blue-600 dark:text-blue-400">
                          SmartOLT device
                        </p>
                        <h2 className="truncate text-lg font-bold text-slate-900 dark:text-white">{olt.name}</h2>
                        {(olt.model || olt.ip_address) && (
                          <p className="truncate text-xs text-slate-500 dark:text-slate-400">
                            {[olt.model, olt.ip_address].filter(Boolean).join(' · ')}
                          </p>
                        )}
                      </div>
                    </div>
                    <span className={`shrink-0 rounded-full px-2.5 py-1 text-[11px] font-bold capitalize ring-1 ring-inset ${subscriptionBadge}`}>
                      {olt.status || 'Unknown'}
                    </span>
                  </div>

                  {(olt.uptime || olt.env_temp) && (
                    <div className="mt-5 grid grid-cols-2 gap-3">
                      {olt.uptime && (
                        <div className="rounded-xl bg-slate-50 p-3 dark:bg-slate-800/70">
                          <p className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Uptime</p>
                          <p className="mt-1 break-words text-sm font-bold text-slate-800 dark:text-slate-100">{olt.uptime}</p>
                        </div>
                      )}
                      {olt.env_temp && (
                        <div className="rounded-xl bg-cyan-50/70 p-3 dark:bg-cyan-400/5">
                          <p className="text-[11px] font-semibold uppercase tracking-wide text-cyan-700 dark:text-cyan-300">Environment temp.</p>
                          <p className="mt-1 text-sm font-bold text-slate-800 dark:text-slate-100">{olt.env_temp}</p>
                        </div>
                      )}
                    </div>
                  )}

                  {(olt.voltage !== null || olt.voltage_read_at || olt.power_state) && (
                    <dl className="mt-5 grid grid-cols-2 gap-x-3 gap-y-4 border-t border-slate-100 pt-4 dark:border-slate-800">
                      {olt.voltage !== null && (
                        <div className="min-w-0">
                          <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Voltage</dt>
                          <dd className="mt-1 text-sm font-semibold text-slate-800 dark:text-slate-100">{olt.voltage} V</dd>
                        </div>
                      )}
                      {olt.voltage_read_at && (
                        <div className="min-w-0">
                          <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Voltage read at</dt>
                          <dd className="mt-1 break-words text-sm font-semibold text-slate-800 dark:text-slate-100">{olt.voltage_read_at}</dd>
                        </div>
                      )}
                      {olt.power_state && (
                        <div className="col-span-2">
                          <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Power state</dt>
                          <dd className="mt-1">
                            <span className={`inline-flex rounded-full px-2.5 py-1 text-xs font-bold capitalize ${powerBadge}`}>
                              {olt.power_state.replaceAll('_', ' ')}
                            </span>
                          </dd>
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
