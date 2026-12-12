import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Badge, Card } from '../components/UI';
import TableScrollModal from '../components/modals/TableScrollModal';
import { onuApi, type OnuListItem, type OnuListResponse } from '../services/apiService';

export const OnuManagementPage: React.FC = () => {
  const [onus, setOnus] = useState<OnuListItem[]>([]);
  const [provider, setProvider] = useState<OnuListResponse['provider'] | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [isRefreshing, setIsRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [searchTerm, setSearchTerm] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [currentPage, setCurrentPage] = useState(1);
  const [rowsPerPage, setRowsPerPage] = useState(10);

  const loadOnus = useCallback(async (refresh = false) => {
    if (!refresh) {
      setIsLoading(true);
    }
    setIsRefreshing(refresh);
    setError(null);
    if (refresh) {
      setCurrentPage(1);
    }

    try {
      const result = refresh ? await onuApi.refresh() : await onuApi.getAll();
      setProvider(result.provider);
      setOnus(result.onus);
    } catch (requestError) {
      console.error('Failed to refresh ONU inventory:', requestError);
      setError(requestError instanceof Error ? requestError.message : 'Failed to load ONUs.');
    } finally {
      setIsLoading(false);
      setIsRefreshing(false);
    }
  }, []);

  useEffect(() => {
    void loadOnus();
  }, [loadOnus]);

  useEffect(() => {
    setCurrentPage(1);
  }, [searchTerm, statusFilter]);

  const filteredOnus = useMemo(() => {
    const normalizedSearch = searchTerm.trim().toLowerCase();

    return onus.filter((onu) => {
      const matchesSearch = !normalizedSearch || [
        onu.name,
        onu.serial_number,
        onu.external_id,
        onu.onu_type_name,
        onu.pon_type,
        onu.gpon_channel,
        onu.olt_name,
        onu.olt_id,
        onu.board,
        onu.port,
        onu.onu_number,
        onu.zone_name,
        onu.zone_id,
        onu.odb_name,
        onu.pppoe_username,
        onu.ip_address,
      ].some((value) => value?.toLowerCase().includes(normalizedSearch));
      const matchesStatus = statusFilter === 'all'
        || onu.status?.toLowerCase() === statusFilter;

      return matchesSearch && matchesStatus;
    });
  }, [onus, searchTerm, statusFilter]);

  const totalPages = Math.max(1, Math.ceil(filteredOnus.length / rowsPerPage));
  const paginatedOnus = useMemo(() => {
    const start = (currentPage - 1) * rowsPerPage;
    return filteredOnus.slice(start, start + rowsPerPage);
  }, [filteredOnus, currentPage, rowsPerPage]);

  const onlineCount = onus.filter((onu) => onu.status?.toLowerCase() === 'online').length;

  return (
    <section className="space-y-6 p-4 sm:p-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-gray-900 dark:text-white">ONU Management</h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            Saved SmartOLT inventory. Refresh to sync ONU connection details and optical levels.
          </p>
        </div>
        <button
          type="button"
          onClick={() => void loadOnus(true)}
          disabled={isLoading || isRefreshing}
          className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
        >
          {isRefreshing ? 'Refreshing...' : isLoading ? 'Loading...' : 'Refresh'}
        </button>
      </div>

      {error && (
        <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
          <p>{error}</p>
          <button type="button" onClick={() => void loadOnus(true)} className="mt-2 font-semibold underline">
            Try SmartOLT refresh again
          </button>
        </div>
      )}

      {!error && (isLoading || (isRefreshing && onus.length === 0)) && (
        <div role="status" className="rounded-xl border border-gray-200 bg-white p-8 text-center text-sm text-gray-500 dark:border-slate-700 dark:bg-slate-900 dark:text-gray-400">
          Loading ONUs...
        </div>
      )}

      {!error && !isLoading && !isRefreshing && onus.length === 0 && (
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

      {!isLoading && onus.length > 0 && (
        <Card title="ONU Inventory" className="overflow-hidden border-none shadow-xl shadow-slate-200/50 dark:shadow-none">
          <div className="mb-6 flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
            <div className="flex w-full flex-col gap-3 sm:flex-row md:w-auto">
              <input
                type="search"
                aria-label="Search ONUs"
                placeholder="Search ONU, serial, username, OLT, zone..."
                value={searchTerm}
                onChange={(event) => setSearchTerm(event.target.value)}
                className="w-full rounded-xl border border-gray-200 bg-gray-100 px-4 py-2.5 text-sm text-gray-900 transition-all focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-transparent dark:bg-slate-700 dark:text-white sm:w-96"
              />
              <select
                aria-label="Filter by ONU status"
                value={statusFilter}
                onChange={(event) => setStatusFilter(event.target.value)}
                className="rounded-xl border border-gray-200 bg-gray-100 px-3 py-2.5 text-sm text-gray-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-transparent dark:bg-slate-700 dark:text-white"
              >
                <option value="all">All statuses</option>
                <option value="online">Online</option>
                <option value="offline">Offline</option>
              </select>
            </div>
            <p className="text-xs text-gray-400">
              Showing {filteredOnus.length} of {onus.length} ONUs · {onlineCount} online
            </p>
          </div>

          <div className="-mx-6 overflow-x-auto">
            <table className="w-full whitespace-nowrap text-sm sm:whitespace-normal">
              <thead className="border-b text-left text-[10px] uppercase tracking-widest text-gray-400 dark:border-slate-800">
                <tr>
                  <th className="px-6 pb-3">ONU</th>
                  <th className="px-6 pb-3">PON Type</th>
                  <th className="px-6 pb-3">Status</th>
                  <th className="px-6 pb-3">OLT / PON</th>
                  <th className="px-6 pb-3">Location</th>
                  <th className="px-6 pb-3">Internet</th>
                  <th className="px-6 pb-3">Optical</th>
                </tr>
              </thead>
              <tbody className="divide-y dark:divide-slate-800">
                {paginatedOnus.length > 0 ? paginatedOnus.map((onu, index) => {
                  const normalizedStatus = onu.status?.toLowerCase() ?? '';
                  const statusVariant = normalizedStatus === 'online' || normalizedStatus === 'offline'
                    ? normalizedStatus
                    : 'unknown';
                  const ponLocation = [
                    onu.board ? `Board ${onu.board}` : null,
                    onu.port ? `Port ${onu.port}` : null,
                    onu.onu_number ? `ONU ${onu.onu_number}` : null,
                  ].filter(Boolean).join(' / ');
                  const opticalValues = [
                    onu.rx_1490 ? `1490: ${onu.rx_1490}` : null,
                    onu.rx_1310 ? `1310: ${onu.rx_1310}` : null,
                  ].filter(Boolean);

                  return (
                    <tr
                      key={onu.id}
                      className={`transition-all hover:bg-gray-100 dark:hover:bg-slate-800/40 ${index % 2 === 0 ? 'bg-gray-50 dark:bg-slate-800/20' : 'bg-white dark:bg-slate-900'}`}
                    >
                      <td className="px-6 py-4">
                        <p className="font-bold text-gray-900 dark:text-gray-100">{onu.name}</p>
                        <p className="mt-1 text-[10px] text-gray-500">{onu.onu_type_name || 'ONU type unknown'}</p>
                        <p className="mt-1 text-xs text-gray-500">{onu.serial_number || 'No serial number'}</p>
                      </td>
                      <td className="px-6 py-4">
                        <p className="font-medium uppercase text-gray-800 dark:text-gray-200">{onu.pon_type || '—'}</p>
                        <p className="mt-1 text-xs text-gray-500">{onu.gpon_channel || 'No GPON channel'}</p>
                      </td>
                      <td className="px-6 py-4">
                        <Badge variant={statusVariant}>{onu.status || 'Unknown'}</Badge>
                        {onu.admin_status && (
                          <p className="mt-1 text-[10px] text-gray-500">Admin: {onu.admin_status}</p>
                        )}
                        {onu.status_changed_at && (
                          <p className="mt-1 text-[10px] text-gray-500">Changed: {onu.status_changed_at}</p>
                        )}
                      </td>
                      <td className="px-6 py-4">
                        <p className="font-medium text-gray-800 dark:text-gray-200">{onu.olt_name || (onu.olt_id ? `OLT ${onu.olt_id}` : '—')}</p>
                        {onu.olt_name && onu.olt_id && (
                          <p className="mt-1 text-xs text-gray-500">ID: {onu.olt_id}</p>
                        )}
                        <p className="mt-1 text-xs text-gray-500">{ponLocation || 'PON location unavailable'}</p>
                      </td>
                      <td className="px-6 py-4">
                        <p className="font-medium text-gray-800 dark:text-gray-200">{onu.zone_name || (onu.zone_id ? `Zone ${onu.zone_id}` : '—')}</p>
                        <p className="mt-1 text-xs text-gray-500">
                          {onu.odb_name ? `${onu.odb_name}${onu.odb_port ? ` · Port ${onu.odb_port}` : ''}` : (onu.address || 'No ODB/address')}
                        </p>
                        {onu.odb_name && onu.address && (
                          <p className="mt-1 text-xs text-gray-500">{onu.address}</p>
                        )}
                      </td>
                      <td className="px-6 py-4">
                        <p className="font-mono text-xs font-semibold text-gray-800 dark:text-gray-200">{onu.pppoe_username || '—'}</p>
                        <p className="mt-1 text-xs text-gray-500">{onu.ip_address || 'No IP address'}</p>
                        {(onu.mode || onu.wan_mode) && (
                          <p className="mt-1 text-[10px] text-gray-500">{[onu.mode, onu.wan_mode].filter(Boolean).join(' · ')}</p>
                        )}
                        {onu.vlan && <p className="mt-1 text-[10px] text-gray-400">VLAN {onu.vlan}</p>}
                      </td>
                      <td className="px-6 py-4">
                        <p className="font-medium text-gray-800 dark:text-gray-200">{onu.signal_quality || 'Unknown'}</p>
                        <p className="mt-1 text-xs text-gray-500">{opticalValues.length > 0 ? opticalValues.join(' · ') : 'No RX readings'}</p>
                      </td>
                    </tr>
                  );
                }) : (
                  <tr>
                    <td colSpan={7} className="py-16 text-center text-gray-400 italic">
                      No ONUs match the current search or status filter.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>

          <TableScrollModal
            currentPage={currentPage}
            setCurrentPage={setCurrentPage}
            totalPages={totalPages}
            rowsPerPage={rowsPerPage}
            setRowsPerPage={setRowsPerPage}
          />
        </Card>
      )}
    </section>
  );
};
