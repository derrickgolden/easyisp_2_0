import React, { useCallback, useEffect, useState } from 'react';
import { oltApi, type OltListItem, type OltListResponse, type SmartOltWebhookEvent } from '../services/apiService';

type WebhookEventStatusFilter = 'pending' | 'processed' | 'failed';

export const OltManagementPage: React.FC = () => {
  const [olts, setOlts] = useState<OltListItem[]>([]);
  const [provider, setProvider] = useState<OltListResponse['provider'] | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [webhookEvents, setWebhookEvents] = useState<SmartOltWebhookEvent[]>([]);
  const [webhookEventStatusFilter, setWebhookEventStatusFilter] = useState<WebhookEventStatusFilter>('pending');
  const [areEventsLoading, setAreEventsLoading] = useState(true);
  const [eventsError, setEventsError] = useState<string | null>(null);

  const loadOlts = useCallback(async (forceRefresh = false) => {
    setIsLoading(true);
    setError(null);

    try {
      const result = forceRefresh ? await oltApi.refresh() : await oltApi.getAll();
      setProvider(result.provider);
      setOlts(result.olts);
    } catch (requestError) {
      console.error('Failed to refresh OLT inventory:', requestError);
      setError(requestError instanceof Error ? requestError.message : 'Failed to load OLTs.');
    } finally {
      setIsLoading(false);
    }
  }, []);

  const loadWebhookEvents = useCallback(async () => {
    setAreEventsLoading(true);
    setEventsError(null);

    try {
      const result = await oltApi.getWebhookEvents();
      setWebhookEvents(result.events);
    } catch (requestError) {
      console.error('Failed to load SmartOLT webhook events:', requestError);
      setEventsError(requestError instanceof Error ? requestError.message : 'Failed to load SmartOLT webhook events.');
    } finally {
      setAreEventsLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadOlts();
    void loadWebhookEvents();
  }, [loadOlts, loadWebhookEvents]);

  const refresh = () => {
    void loadOlts(true);
    void loadWebhookEvents();
  };

  const filteredWebhookEvents = webhookEvents.filter(
    (event) => event.processing_status === webhookEventStatusFilter,
  );

  return (
    <section className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-gray-900 dark:text-white">OLT Management</h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            OLTs configured with your selected gateway provider.
          </p>
        </div>
        <button
          type="button"
          onClick={refresh}
          disabled={isLoading || areEventsLoading}
          className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
        >
          {isLoading || areEventsLoading ? 'Loading...' : 'Refresh'}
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

      {/* <section className="space-y-4 border-t border-slate-200 pt-6 dark:border-slate-800">
        <div>
          <h2 className="text-xl font-bold text-slate-900 dark:text-white">SmartOLT webhook events</h2>
          <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
            Events received for your organization.
          </p>
        </div>
        <div>
          <label htmlFor="webhook-event-status" className="mr-2 text-sm font-medium text-slate-700 dark:text-slate-300">
            Status
          </label>
          <select
            id="webhook-event-status"
            value={webhookEventStatusFilter}
            onChange={(event) => setWebhookEventStatusFilter(event.target.value as WebhookEventStatusFilter)}
            className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
          >
            <option value="pending">Pending</option>
            <option value="processed">Processed</option>
            <option value="failed">Failed</option>
          </select>
        </div>

        {eventsError && (
          <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
            <p>{eventsError}</p>
            <button type="button" onClick={() => void loadWebhookEvents()} className="mt-2 font-semibold underline">
              Try again
            </button>
          </div>
        )}

        {!eventsError && areEventsLoading && (
          <div role="status" className="rounded-xl border border-gray-200 bg-white p-6 text-center text-sm text-gray-500 dark:border-slate-700 dark:bg-slate-900 dark:text-gray-400">
            Loading webhook events...
          </div>
        )}

        {!eventsError && !areEventsLoading && webhookEvents.length === 0 && (
          <div className="rounded-xl border border-gray-200 bg-white p-6 text-center text-sm text-gray-500 dark:border-slate-700 dark:bg-slate-900 dark:text-gray-400">
            No SmartOLT webhook events received yet.
          </div>
        )}

        {!eventsError && !areEventsLoading && webhookEvents.length > 0 && (
          filteredWebhookEvents.length === 0 ? (
            <div className="rounded-xl border border-gray-200 bg-white p-6 text-center text-sm text-gray-500 dark:border-slate-700 dark:bg-slate-900 dark:text-gray-400">
              No {webhookEventStatusFilter} SmartOLT webhook events.
            </div>
          ) : (
            <div className="space-y-3">
              {filteredWebhookEvents.map((event) => (
              <article key={event.id} className="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div className="min-w-0">
                    <h3 className="break-all font-semibold text-slate-900 dark:text-white">{event.event_type}</h3>
                    <p className="mt-1 break-all text-xs text-slate-500 dark:text-slate-400">
                      ID: {event.event_id} · Received: {event.received_at}
                    </p>
                  </div>
                  <span className="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold capitalize text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                    {event.processing_status}
                  </span>
                  </div>
                {event.error_message && (
                  <p className="mt-3 text-sm text-red-600 dark:text-red-400">{event.error_message}</p>
                )}
                <details className="mt-3">
                  <summary className="cursor-pointer text-sm font-medium text-blue-700 dark:text-blue-400">Payload</summary>
                  <pre className="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs text-slate-700 dark:bg-slate-950 dark:text-slate-300">
                    {JSON.stringify(event.payload, null, 2)}
                  </pre>
                </details>
              </article>
              ))}
            </div>
          )
        )}
      </section> */}
    </section>
  );
};
