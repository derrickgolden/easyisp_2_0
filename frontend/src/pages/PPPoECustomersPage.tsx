
import React, { useState, useMemo, useEffect } from 'react';
import { Card, Badge, Modal } from '../components/UI';
import { Customer, Package, Site } from '../types';
import { customersApi, packagesApi, sitesApi } from '../services/apiService';
import { CustomerModal } from '../components/modals/CustomerModal';
import { STORAGE_KEYS } from '../constants/storage';
import { useNavigate } from 'react-router-dom';
import TableScrollModal from '../components/modals/TableScrollModal';
import BulkSmsModal from '../components/modals/BulkSmsModal';
import { toast } from 'sonner';
import { usePermissions } from '../hooks/usePermissions';
import { BulkExpiryDateModal } from '../components/modals/BulkExpiryDateModal';

export const PPPoECustomersPage: React.FC = () => {
  const navigate = useNavigate();
  const [showFilters, setShowFilters] = useState(false);
  const [currentPage, setCurrentPage] = useState(1);
  const [rowsPerPage, setRowsPerPage] = useState(10);
  const [isPolling, setIsPolling] = useState(false);
  
  // Filter States
  const [filters, setFilters] = useState<{ [key: string]: string }>(() => {
    const saved = sessionStorage.getItem('customerFilters');
    return saved ? JSON.parse(saved) : {
      siteFilter: '',
      statusFilter: '',
      connectivityFilter: 'all' as 'all' | 'online' | 'offline',
      packageFilter: '',
      locationFilter: '',
      apartmentFilter: '',
      houseNoFilter: '',
      searchTerm: '',
    };
  });

  const { siteFilter, statusFilter, connectivityFilter, packageFilter, locationFilter, apartmentFilter, houseNoFilter, searchTerm } = filters;

  const [editingCustomer, setEditingCustomer] = useState<Partial<Customer> | null>(null);
  const [isCustomerModalOpen, setIsCustomerModalOpen] = useState(false);
  const [packages, setPackages] = useState<Package[]>(() => JSON.parse(localStorage.getItem(STORAGE_KEYS.PACKAGES) || '[]'));
  const [customers, setCustomers] = useState<Customer[]>(() => JSON.parse(localStorage.getItem(STORAGE_KEYS.CUSTOMERS) || '[]'));
  const [sites, setSites] = useState<Site[]>(() => JSON.parse(localStorage.getItem(STORAGE_KEYS.SITES) || '[]'));
  const [isBulkSmsOpen, setIsBulkSmsOpen] = useState(false);
  const [isBulkExpiryDateOpen, setIsBulkExpiryDateOpen] = useState(false);
  const { can } = usePermissions();

  // Upload state
  const [isUploading, setIsUploading] = useState(false);
  const [uploadProgress, setUploadProgress] = useState(0);
  const [isUploadConfigModalOpen, setIsUploadConfigModalOpen] = useState(false);
  const [pendingUploadFile, setPendingUploadFile] = useState<File | null>(null);
  const [uploadPackageId, setUploadPackageId] = useState('');
  const [uploadFallbackLocation, setUploadFallbackLocation] = useState('');

  // Delete all state
  const [isDeleteAllModalOpen, setIsDeleteAllModalOpen] = useState(false);
  const [isDeletingAll, setIsDeletingAll] = useState(false);
  const [deleteAllProgress, setDeleteAllProgress] = useState(0);

  useEffect(() => {
    fetchSites();
    fetchPackages();
    fetchCustomers();
  }, []);

  useEffect(() => {
    sessionStorage.setItem('customerFilters', JSON.stringify(filters));
  }, [filters]);

  useEffect(() => {
    setCurrentPage(1);
  }, [filters]);

  const fetchPackages = async () => {
    try {
      const res = await packagesApi.getAll();
  const packagesList = Array.isArray(res) ? res : (res.data || []);
  setPackages(packagesList);
  localStorage.setItem(STORAGE_KEYS.PACKAGES, JSON.stringify(packagesList));
    } catch (error) {
      console.error('Error fetching packages:', error);
    }
  };

  const fetchCustomers = async () => {
    try {
      setIsPolling(true);
      const customersRes = await customersApi.getAll();
      const customersList = customersRes.data || [];
      setCustomers(customersList);

      localStorage.setItem(STORAGE_KEYS.CUSTOMERS, JSON.stringify(customersList));
    } catch (error) {
      console.error('Error loading initial data:', error);
    } finally {
      setIsPolling(false);
    }
  };

  const fetchSites = async () => {
      try {
        const res = await sitesApi.getAll();
        const sitesList = res.data || [];
        setSites(sitesList);
        localStorage.setItem(STORAGE_KEYS.SITES, JSON.stringify(sitesList));
      } catch (error) {
        console.error('Error fetching sites:', error);
      }
    };

  // Stats Calculations
  const stats = useMemo(() => {
    return {
      total: customers.length,
      active: customers.filter(c => c.status === 'active').length,
      expired: customers.filter(c => c.status === 'expired').length,
      online: customers.filter(c => c.isOnline).length,
    };
  }, [customers]);

  const getLocationText = (value: unknown) => {
    if (typeof value === 'string') return value;
    if (value && typeof value === 'object' && 'name' in value) {
      return String((value as { name?: unknown }).name ?? '');
    }
    return '';
  };

  const filteredCustomers = useMemo(() => {
    return customers.filter(c => {
      // Basic Search
      const normalizedSearch = searchTerm.trim().toLowerCase();
      const fullName = `${c.firstName} ${c.lastName}`.toLowerCase();
      const apartmentSearchText = `${c.apartment || ''} ${c.houseNo || ''}`.toLowerCase();
      const matchesSearch = fullName.includes(normalizedSearch) ||
                            c.phone.toLowerCase().includes(normalizedSearch) ||
                            c.radiusUsername?.toLowerCase().includes(normalizedSearch) ||
                            c.email?.toLowerCase().includes(normalizedSearch) ||
                            apartmentSearchText.includes(normalizedSearch);
      
      if (!matchesSearch) return false;

      // Advanced Filters
      const matchesSite = !siteFilter || c.nasIpAddress === siteFilter;
      const matchesStatus = !statusFilter || c.status === statusFilter;
      const matchesPackage = !packageFilter || c.packageId === packageFilter;
      const locationText = getLocationText(c.location);
      const matchesLocation = !locationFilter || locationText.toLowerCase().includes(locationFilter.toLowerCase());
      const matchesApartment = !apartmentFilter || c.apartment.toLowerCase().includes(apartmentFilter.toLowerCase());
      const matchesHouseNo = !houseNoFilter || c.houseNo.toLowerCase().includes(houseNoFilter.toLowerCase());
      
      const isOnline = !!c.isOnline;
      const matchesConnectivity = connectivityFilter === 'all' || 
                                (connectivityFilter === 'online' ? isOnline : !isOnline);

      return matchesSite && matchesStatus && matchesPackage && matchesLocation && 
             matchesApartment && matchesHouseNo && matchesConnectivity;
    });
  }, [customers, filters]);

  // 3. PAGINATE LAST (slice only what the eye can see)
  const paginatedData = useMemo(() => {
    const start = (currentPage - 1) * rowsPerPage;
    return filteredCustomers.slice(start, start + rowsPerPage);
  }, [filteredCustomers, currentPage, rowsPerPage]);

  const totalPages = Math.ceil(filteredCustomers.length / rowsPerPage);

  const resetFilters = () => {
    setFilters({
      siteFilter: '',
      statusFilter: '',
      connectivityFilter: 'all',
      packageFilter: '',
      locationFilter: '',
      apartmentFilter: '',
      houseNoFilter: '',
      searchTerm: '',
    });
  };

  const activeFilterCount = [
    siteFilter, statusFilter, packageFilter, locationFilter, apartmentFilter, houseNoFilter
  ].filter(Boolean).length + (connectivityFilter !== 'all' ? 1 : 0);

  const onAdd=() => { 
    setEditingCustomer({ connectionType: 'PPPoE', installationFee: 0 }); 
    setIsCustomerModalOpen(true); 
  }

  useEffect(() => {
    if (!uploadPackageId && packages.length > 0) {
      setUploadPackageId(packages[0].id);
    }
  }, [packages, uploadPackageId]);

  const resetUploadConfig = () => {
    setPendingUploadFile(null);
    setUploadFallbackLocation('');
    setUploadPackageId(packages[0]?.id || '');
  };

  const processCustomerUpload = async (file: File) => {
    setIsUploading(true);
    setUploadProgress(0);

    try {
      const text = await file.text();
      const lines = text.trim().split('\n');

      if (lines.length < 2) {
        toast.error('CSV file must contain at least a header row and one data row');
        return;
      }

      const parseCsvLine = (line: string) => {
        const values: string[] = [];
        let currentValue = '';
        let insideQuotes = false;

        for (let index = 0; index < line.length; index++) {
          const character = line[index];
          const nextCharacter = line[index + 1];

          if (character === '"' && insideQuotes && nextCharacter === '"') {
            currentValue += '"';
            index++;
            continue;
          }

          if (character === '"') {
            insideQuotes = !insideQuotes;
            continue;
          }

          if (character === ',' && !insideQuotes) {
            values.push(currentValue.trim());
            currentValue = '';
            continue;
          }

          currentValue += character;
        }

        values.push(currentValue.trim());
        return values;
      };

      const normalizeHeader = (value: string) => value.trim().toLowerCase();

      const headers = parseCsvLine(lines[0]);
      const headerMap = new Map(headers.map((header, index) => [normalizeHeader(header), index] as const));

      const getColumnValue = (row: string[], aliases: string[]) => {
        for (const alias of aliases) {
          const index = headerMap.get(normalizeHeader(alias));
          if (index !== undefined) {
            const raw = row[index] ?? '';
            const val = String(raw).trim();
            // Treat literal NULL / null / nil as empty (exported DB NULLs)
            if (!val || ['null', 'nil'].includes(val.toLowerCase())) return '';
            return val;
          }
        }
        return '';
      };

      const requiredHeaderGroups = [
        { label: 'name', aliases: ['Full Names', 'Name'] },
        { label: 'phone', aliases: ['Tel', 'Phone'] },
        { label: 'username', aliases: ['Username', 'Radius Username', 'Account2'] },
      ];
      const missingRequiredHeaders = requiredHeaderGroups
        .filter(group => !group.aliases.some(alias => headerMap.has(normalizeHeader(alias))))
        .map(group => group.label);

      if (missingRequiredHeaders.length > 0) {
        toast.error(
          'CSV headers do not match the expected format. Missing: ' + missingRequiredHeaders.join(', ')
        );
        return;
      }

      const selectedPackage = packages.find(pkg => pkg.id === uploadPackageId);
      console.log('Selected package for upload:', selectedPackage);
      if (!selectedPackage) {
        toast.error('Please select a valid package before uploading.');
        return;
      }

      const defaultSite = sites[0];
      if (!defaultSite) {
        toast.error('No sites available. Please create a site first.');
        return;
      }

      const normalizedFallbackLocation = uploadFallbackLocation.trim();
      const dataRows = lines.slice(1);
      const customersToCreate = [];
      let packageFallbackCount = 0;

      const normalizeSpeedToken = (value: string) => value.replace(/\s+/g, '').toUpperCase();

      const findPackageBySpeedPair = (rawValue: string) => {
        const normalizedValue = normalizeSpeedToken(rawValue);
        if (!normalizedValue.includes('/')) return null;

        const [csvDown, csvUp] = normalizedValue.split('/');
        if (!csvDown || !csvUp) return null;

        return packages.find(pkg => {
          const pkgDown = normalizeSpeedToken(pkg.speed_down || '');
          const pkgUp = normalizeSpeedToken(pkg.speed_up || '');
          return pkgDown === csvDown && pkgUp === csvUp;
        }) || null;
      };

      const parseExpiryDate = (rawValue: string): Date | null => {
        const value = rawValue.trim();
        if (!value) return null;

        // Support YYYY-MM-DD and DD/MM/YYYY style values from CSV exports.
        const slashMatch = value.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})(?:\s+(\d{1,2}):(\d{2}):(\d{2})\s*(AM|PM))?$/i);
        if (slashMatch) {
          const day = Number(slashMatch[1]);
          const month = Number(slashMatch[2]);
          const year = Number(slashMatch[3]);
          const hoursPart = slashMatch[4] ? Number(slashMatch[4]) : 0;
          const minutesPart = slashMatch[5] ? Number(slashMatch[5]) : 0;
          const secondsPart = slashMatch[6] ? Number(slashMatch[6]) : 0;
          const meridiem = slashMatch[7]?.toUpperCase();

          let hours = hoursPart;
          if (meridiem === 'PM' && hours < 12) {
            hours += 12;
          } else if (meridiem === 'AM' && hours === 12) {
            hours = 0;
          }

          const parsed = new Date(year, month - 1, day, hours, minutesPart, secondsPart);
          if (
            parsed.getFullYear() === year &&
            parsed.getMonth() === month - 1 &&
            parsed.getDate() === day
          ) {
            return parsed;
          }
          return null;
        }

        const parsed = new Date(value);
        if (Number.isNaN(parsed.getTime())) return null;
        return new Date(parsed.getFullYear(), parsed.getMonth(), parsed.getDate());
      };

      for (let i = 0; i < dataRows.length; i++) {
        const row = parseCsvLine(dataRows[i]);
        if (!row.length || row.every(cell => !cell)) {
          continue;
        }

        const fullName = getColumnValue(row, ['Full Names', 'Name']);
        const nameParts = fullName.split(/\s+/).filter(Boolean);
        const firstName = nameParts[0] || fullName;
        const lastName = nameParts.slice(1).join(' ') || firstName;
        const csvLocation = getColumnValue(row, ['Location']);
        const dueDateValue = getColumnValue(row, ['Due Date', 'Expiry Date', 'Expiry']);
        const parsedExpiryDate = parseExpiryDate(dueDateValue);
        const statusValue = getColumnValue(row, ['Status']).toLowerCase();
        const phoneValue = getColumnValue(row, ['Tel', 'Phone']);
        const usernameValue = getColumnValue(row, ['Account2', 'Username', 'Radius Username']);
        // Prefer an explicit "Radius Password" column if present; fall back to generic "Password" or username
        const passwordValue = getColumnValue(row, ['Radius Password', 'Password']) || usernameValue;
        const packageMbpsValue = getColumnValue(row, ['Package MBPS', 'Package Mbps', 'Package']);
        const matchedPackage = findPackageBySpeedPair(packageMbpsValue);

        if (packageMbpsValue && !matchedPackage) {
          packageFallbackCount++;
        }

        const customer = {
          first_name: firstName,
          last_name: lastName,
          email: getColumnValue(row, ['Email']) || undefined,
          phone: phoneValue,
          house_no: getColumnValue(row, ['HouseNumber', 'House Number', 'House No']) || undefined,
          apartment: getColumnValue(row, ['Apartment']) || undefined,
          location: csvLocation || normalizedFallbackLocation || undefined,
          ip_address: getColumnValue(row, ['IP Address', 'Ip']) || undefined,
          mac_address: getColumnValue(row, ['Mac', 'MAC Address']) || undefined,
          expiry_date: parsedExpiryDate ? parsedExpiryDate.toISOString().split('T')[0] : undefined,
          radius_username: usernameValue,
          radius_password: passwordValue,
          connection_type: 'PPPoE',
          package_id: matchedPackage?.id || selectedPackage.id,
          site_id: defaultSite.id,
          installation_fee: 0,
          status: statusValue === 'expired' || statusValue === 'suspended' ? statusValue : 'active',
          balance: 0,
          created_at: new Date().toISOString(),
        };

        customersToCreate.push(customer);
      }

      if (!customersToCreate.length) {
        toast.error('No customers found in the CSV file.');
        return;
      }

      if (packageFallbackCount > 0) {
        toast.warning(
          `${packageFallbackCount} row${packageFallbackCount > 1 ? 's' : ''} had no matching package speed and used the selected fallback package.`
        );
      }

      // Helper function to create customer with retry and delay
      const createCustomerWithRetry = async (customer: any, attempt = 1): Promise<boolean> => {
        const maxAttempts = 3;
        const baseDelay = 2000; // 2000ms initial delay

        try {
          await customersApi.create(customer);
          return true;
        } catch (error: any) {
          // Check if it's a rate limit error (429)
          if (error.status === 429 && attempt < maxAttempts) {
            // Exponential backoff: 2000ms, 4000ms, 8000ms
            const delay = baseDelay * (2 ** (attempt - 1));
            console.log(`Rate limited. Retrying in ${delay}ms (attempt ${attempt}/${maxAttempts})`);
            await new Promise(resolve => setTimeout(resolve, delay));
            return createCustomerWithRetry(customer, attempt + 1);
          }
          throw error;
        }
      };

      // Create customers with rate limiting
      let successCount = 0;
      let errorCount = 0;
      console.log('Starting customer upload:', customersToCreate);

      for (let i = 0; i < customersToCreate.length; i++) {
        try {
          await createCustomerWithRetry(customersToCreate[i]);
          successCount++;
        } catch (error) {
          console.error(`Failed to create customer ${JSON.stringify(customersToCreate[i])}:`, error);
          errorCount++;
        }

        // Add delay between requests to avoid rate limiting (2000ms)
        if (i < customersToCreate.length - 1) {
          await new Promise(resolve => setTimeout(resolve, 2000));
        }

        setUploadProgress(Math.round(((i + 1) / customersToCreate.length) * 100));
      }

      // Refresh customers list
      await fetchCustomers();

      if (successCount > 0) {
        toast.success(`Successfully uploaded ${successCount} customer${successCount > 1 ? 's' : ''}`);
      }

      if (errorCount > 0) {
        toast.error(`Failed to upload ${errorCount} customer${errorCount > 1 ? 's' : ''}`);
      }

    } catch (error) {
      console.error('Error uploading customers:', error);
      toast.error('Failed to upload customers. Please check the file format.');
    } finally {
      setIsUploading(false);
      setUploadProgress(0);
      setIsUploadConfigModalOpen(false);
      resetUploadConfig();
    }
  };

  const handleUploadCustomers = () => {
    const input = document.createElement('input');
    input.type = 'file';
    input.accept = '.csv';
    input.onchange = (e) => {
      const file = (e.target as HTMLInputElement).files?.[0];
      if (!file) return;

      if (!packages.length) {
        toast.error('No packages available. Please create a package first.');
        return;
      }

      if (!sites.length) {
        toast.error('No sites available. Please create a site first.');
        return;
      }

      setPendingUploadFile(file);
      setUploadPackageId(prev => prev || packages[0].id);
      setIsUploadConfigModalOpen(true);
    };
    input.click();
  };

  const handleStartUpload = async () => {
    if (!pendingUploadFile) {
      toast.error('Please select a CSV file first.');
      return;
    }

    if (!uploadPackageId) {
      toast.error('Please choose a package for imported customers.');
      return;
    }

    await processCustomerUpload(pendingUploadFile);
  };

  const handleDownloadCustomers = () => {
    // Prepare CSV data from filtered customers
    const headers = [
      'First Name',
      'Last Name',
      'Phone',
      'Email',
      'Status',
      'Package',
      'Expiry Date',
      'Radius Username',
      'Radius Password',
      'Location',
      'Apartment',
      'House No',
      'Connection Type',
      'Site',
      'Balance',
      'Is Online'
    ];

    const csvRows = [
      headers.join(','),
      ...filteredCustomers.map(customer => {
        const site = sites.find(s => s.id === customer.siteId);
        return [
          `"${customer.firstName}"`,
          `"${customer.lastName}"`,
          `"${customer.phone}"`,
          `"${customer.email || ''}"`,
          `"${customer.status}"`,
          `"${customer.package?.name || ''}"`,
          `"${new Date(customer.expiryDate).toISOString().split('T')[0]}"`,
          `"${customer.radiusUsername}"`,
          `"${customer.radiusPassword}"`,
          `"${getLocationText(customer.location)}"`,
          `"${customer.apartment || ''}"`,
          `"${customer.houseNo || ''}"`,
          `"${customer.connectionType || ''}"`,
          `"${site?.name || ''}"`,
          `"${customer.balance || 0}"`,
          `"${customer.isOnline ? 'Yes' : 'No'}"`
        ].join(',');
      })
    ];

    const csvContent = csvRows.join('\n');
    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    const url = URL.createObjectURL(blob);
    
    link.setAttribute('href', url);
    link.setAttribute('download', `customers_${new Date().toISOString().split('T')[0]}.csv`);
    link.style.visibility = 'hidden';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
  };

  const handleDeleteAllCustomers = async () => {
    setIsDeletingAll(true);
    setDeleteAllProgress(0);

    try {
      let successCount = 0;
      let errorCount = 0;

      for (let i = 0; i < customers.length; i++) {
        try {
          await customersApi.delete(customers[i].id);
          successCount++;
        } catch (error) {
          console.error(`Failed to delete customer ${customers[i].id}:`, error);
          errorCount++;
        }

        // Pace requests so the API rate limiter is less likely to reject batch deletes.
        if (i < customers.length - 1) {
          await new Promise(resolve => setTimeout(resolve, 350));
        }

        setDeleteAllProgress(Math.round(((i + 1) / customers.length) * 100));
      }

      // Refresh customers list
      await fetchCustomers();

      if (successCount > 0) {
        toast.success(`Successfully deleted ${successCount} customer${successCount > 1 ? 's' : ''}`);
      }

      if (errorCount > 0) {
        toast.error(`Failed to delete ${errorCount} customer${errorCount > 1 ? 's' : ''}`);
      }

      setIsDeleteAllModalOpen(false);
    } catch (error) {
      console.error('Error deleting customers:', error);
      toast.error('Failed to delete customers.');
    } finally {
      setIsDeletingAll(false);
      setDeleteAllProgress(0);
    }
  };

  return (
    <div className="space-y-6 animate-in slide-in-from-bottom-4 duration-500">
      {/* Top Stats Summary Bar */}
      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div className="bg-white dark:bg-slate-900 p-5 rounded-[2rem] border border-gray-100 dark:border-slate-800 shadow-sm">
          <div className="flex items-center justify-center gap-3 mb-2">
            <div className="w-8 h-8 rounded-xl bg-blue-100 dark:bg-blue-900/30 text-blue-600 flex items-center justify-center">
              <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" /></svg>
            </div>
            <span className="text-[10px] font-black uppercase text-blue-400 tracking-widest">Total Users</span>
          </div>
          <p className="text-3xl font-black text-center text-blue-900 dark:text-blue-400 leading-none">{stats.total}</p>
        </div>

        <div className="bg-white dark:bg-slate-900 p-5 rounded-[2rem] border border-gray-100 dark:border-slate-800 shadow-sm">
          <div className="flex items-center justify-center gap-3 mb-2">
            <div className="w-8 h-8 rounded-xl bg-lime-100 text-lime-700 dark:bg-lime-900/30 dark:text-lime-400 flex items-center justify-center">
              <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
            </div>
            <span className="text-[10px] font-black uppercase text-lime-700 dark:text-lime-400 tracking-widest">Active Users</span>
          </div>
          <p className="text-3xl font-black text-center text-lime-600 dark:text-lime-400 leading-none">{stats.active}</p>
        </div>

        <div className="bg-white dark:bg-slate-900 p-5 rounded-[2rem] border border-gray-100 dark:border-slate-800 shadow-sm">
          <div className="flex items-center justify-center gap-3 mb-2">
            <div className="w-8 h-8 rounded-xl bg-red-100 dark:bg-red-900/30 text-red-600 flex items-center justify-center">
              <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
            </div>
            <span className="text-[10px] font-black uppercase text-red-500 tracking-widest">Expired Users</span>
          </div>
          <p className="text-3xl font-black text-center text-red-600 dark:text-red-400 leading-none">{stats.expired}</p>
        </div>

        <div className="bg-white dark:bg-slate-900 p-5 rounded-[2rem] border border-gray-100 dark:border-slate-800 shadow-sm">
          <div className="flex items-center justify-center gap-3 mb-2">
            <div className="w-8 h-8 rounded-xl bg-green-100 dark:bg-green-900/30 text-green-600 flex items-center justify-center">
              <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
            </div>
            <span className="text-[10px] font-black uppercase text-green-500 tracking-widest">Online Users</span>
          </div>
          <p className="text-3xl font-black text-center text-green-600 dark:text-green-400 leading-none">{stats.online}</p>
        </div>
      </div>

      <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-6 p-1">
        {/* Left: Title & Subtitle */}
        <div className="space-y-1">
          <h2 className="text-2xl font-black tracking-tight text-slate-900 dark:text-white flex items-center gap-2">
            Customer Database
          </h2>
          <p className="text-sm text-slate-500 font-medium">Manage subscribers, connections, and billing status.</p>
        </div>

        {/* Right: Action Group */}
        <div className="flex items-center justify-between gap-2 flex-wrap sm:flex-nowrap">
          
          {/* Filter Button */}
          <button 
            type="button"
            onClick={() => setShowFilters(!showFilters)}
            className={`relative px-4 py-2.5 rounded-xl text-sm font-bold transition-all flex items-center gap-2 border ${
              showFilters || activeFilterCount > 0 
              ? 'bg-blue-600 border-blue-600 text-white shadow-md shadow-blue-500/20' 
              : 'bg-white border-slate-200 dark:bg-slate-900 dark:border-slate-800 text-slate-600 hover:border-blue-400 dark:hover:border-blue-500'
            }`}
          >
            <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2.5} d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
            </svg>
            <span className="sm:inline">Filters</span>
            {activeFilterCount > 0 && (
              <span className={`flex items-center justify-center w-5 h-5 text-[10px] rounded-full ${showFilters ? 'bg-white text-blue-600' : 'bg-blue-600 text-white'}`}>
                {activeFilterCount}
              </span>
            )}
          </button>

          {/* Utilities Group (Import/Export/SMS) */}
          <div className="flex bg-slate-100 dark:bg-slate-800 p-1 rounded-xl items-center">
            <button 
              title={isUploading ? `Uploading... ${uploadProgress}%` : "Upload Customers"}
              onClick={handleUploadCustomers}
              disabled={isUploading}
              className={`p-2 rounded-lg transition-all ${
                isUploading 
                  ? 'bg-blue-100 dark:bg-blue-900/30 text-blue-600 cursor-not-allowed' 
                  : 'hover:bg-white dark:hover:bg-slate-700 text-slate-500'
              }`}
            >
              {isUploading ? (
                <svg className="w-5 h-5 animate-spin" fill="none" viewBox="0 0 24 24">
                  <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                  <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
              ) : (
                <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                </svg>
              )}
            </button>
            <div className="w-px h-4 bg-slate-300 dark:bg-slate-600 mx-1" />
            <button 
              title="Download CSV"
              onClick={handleDownloadCustomers}
              className="p-2 hover:bg-white dark:hover:bg-slate-700 rounded-lg text-slate-500 transition-all"
            >
              <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" /></svg>
            </button>
            <div className="w-px h-4 bg-slate-300 dark:bg-slate-600 mx-1" />
            {can('send-bulk-messages') && (
              <button 
                title="Send Bulk SMS"
                className="p-2 hover:bg-white dark:hover:bg-slate-700 rounded-lg text-slate-500 transition-all"
                onClick={() => setIsBulkSmsOpen(true)}
              >
                <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" /></svg>
              </button>
            )}
            <div className="w-px h-4 bg-slate-300 dark:bg-slate-600 mx-1" />
            {can('change-bulk-expiry-date') && (
              <button 
                title="Change Bulk Expiry Date"
                className="p-2 hover:bg-white dark:hover:bg-slate-700 rounded-lg text-slate-500 transition-all"
                onClick={() => setIsBulkExpiryDateOpen(true)}
              >
                <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" /></svg>
              </button>
            )}
            {can('delete-customers') && (
              <button 
                title="Delete All Customers"
                className="p-2 hover:bg-red-100 dark:hover:bg-red-900/30 rounded-lg text-red-500 transition-all"
                onClick={() => setIsDeleteAllModalOpen(true)}
                disabled={true}
              >
                {/* <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" /></svg> */}
              </button>
            )}
          </div>

          {/* Primary Action */}
          {
            can('create-customers') && (
              <button 
                type="button"
                onClick={onAdd}
                className="bg-blue-600 hover:bg-blue-700 justify-self-end active:scale-95 text-white px-5 py-2.5 rounded-xl text-sm font-black shadow-lg shadow-blue-500/25 transition-all flex items-center gap-2"
              >
                <div className="bg-white/20 rounded-lg p-0.5">
                  <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3}><path strokeLinecap="round" strokeLinejoin="round" d="M12 4v16m8-8H4" /></svg>
                </div>
                Register <span className="">Customer</span>
              </button>
            )
          }
        </div>
      </div>

      {/* Advanced Filter Panel */}
      {showFilters && (
        <Card title="Advanced Parameters" className="animate-in slide-in-from-top-4 duration-300 border-none shadow-xl bg-gray-50/50 dark:bg-slate-900/50">
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <div className="space-y-1">
              <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Network Site</label>
              <select 
                value={siteFilter}
                onChange={e => setFilters(prev => ({ ...prev, siteFilter: e.target.value }))}
                className="w-full bg-white dark:bg-slate-800 border-none rounded-xl text-xs p-2.5 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white appearance-none font-bold"
              >
                <option value="">All Sites</option>
                {sites.map(s => <option key={s.id} value={s.ip_address}>{s.name}</option>)}
              </select>
            </div>
            
            <div className="space-y-1">
              <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Account Status</label>
              <select 
                value={statusFilter}
                onChange={e => setFilters(prev => ({ ...prev, statusFilter: e.target.value }))}
                className="w-full bg-white dark:bg-slate-800 border-none rounded-xl text-xs p-2.5 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white appearance-none font-bold"
              >
                <option value="">All Statuses</option>
                <option value="active">Active</option>
                <option value="expired">Expired</option>
                <option value="suspended">Paused</option>
              </select>
            </div>

            <div className="space-y-1">
              <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Live Connectivity</label>
              <div className="flex bg-white dark:bg-slate-800 rounded-xl p-1 gap-1 border border-transparent focus-within:ring-2 focus-within:ring-blue-500">
                {(['all', 'online', 'offline'] as const).map(mode => (
                  <button
                    key={mode}
                    onClick={() => setFilters(prev => ({ ...prev, connectivityFilter: mode }))}
                    className={`flex-1 py-1.5 rounded-lg text-[10px] font-black uppercase tracking-tighter transition-all ${
                      connectivityFilter === mode 
                      ? 'bg-blue-600 text-white shadow-sm' 
                      : 'text-gray-400 hover:text-gray-600'
                    }`}
                  >
                    {mode}
                  </button>
                ))}
              </div>
            </div>

            <div className="space-y-1">
              <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Internet Package</label>
              <select 
                value={packageFilter}
                onChange={e => setFilters(prev => ({ ...prev, packageFilter: e.target.value }))}
                className="w-full bg-white dark:bg-slate-800 border-none rounded-xl text-xs p-2.5 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white appearance-none font-bold"
              >
                <option value="">All Packages</option>
                {packages.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
              </select>
            </div>

            <div className="space-y-1">
              <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Area Location</label>
              <input 
                type="text" 
                placeholder="e.g. Githurai" 
                value={locationFilter}
                onChange={e => setFilters(prev => ({ ...prev, locationFilter: e.target.value }))}
                className="w-full bg-white dark:bg-slate-800 border-none rounded-xl text-xs p-2.5 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white"
              />
            </div>

            <div className="space-y-1">
              <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Apartment / Bldg</label>
              <input 
                type="text" 
                placeholder="e.g. Hadasa" 
                value={apartmentFilter}
                onChange={e => setFilters(prev => ({ ...prev, apartmentFilter: e.target.value }))}
                className="w-full bg-white dark:bg-slate-800 border-none rounded-xl text-xs p-2.5 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white"
              />
            </div>

            <div className="space-y-1">
              <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Hse / Unit No</label>
              <input 
                type="text" 
                placeholder="e.g. A4" 
                value={houseNoFilter}
                onChange={e => setFilters(prev => ({ ...prev, houseNoFilter: e.target.value }))}
                className="w-full bg-white dark:bg-slate-800 border-none rounded-xl text-xs p-2.5 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white"
              />
            </div>

            <div className="flex items-end">
              <button 
                onClick={resetFilters}
                className="w-full py-2.5 text-xs font-black text-red-500 hover:text-red-600 transition-colors uppercase tracking-widest"
              >
                Clear All Filters
              </button>
            </div>
          </div>
        </Card>
      )}

      <Card title="Subscribers" className="border-none shadow-xl shadow-slate-200/50 dark:shadow-none overflow-hidden">
        <div className="flex flex-col md:flex-row justify-between items-center mb-6 gap-4">
          <div className="relative w-full md:w-96">
            <span className="absolute inset-y-0 left-0 pl-3 flex items-center text-gray-400">
              <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
            </span>
            <input 
              type="text" 
              placeholder="Search by name, username, phone or email..." 
              value={searchTerm}
              onChange={(e) => setFilters(prev => ({ ...prev, searchTerm: e.target.value }))}
              className="w-full pl-10 pr-4 py-2.5 bg-gray-200 dark:bg-slate-700 border border-gray-500 dark:border-transparent rounded-xl text-sm focus:border-none focus:ring-2 focus:ring-blue-500 transition-all text-gray-900 dark:text-white"
            />
          </div>
          <div className="flex items-center gap-4">
            <p className="text-xs text-gray-400 italic">Showing {filteredCustomers.length} of {customers.length} subscribers</p>
          </div>
        </div>

        <div className="overflow-x-auto -mx-6">
          <table className="w-full text-sm whitespace-nowrap sm:whitespace-normal">
            <thead className="text-left text-gray-400 uppercase text-[10px] tracking-widest border-b dark:border-slate-800">
              <tr>
                <th className="pb-3 px-6">Customer</th>
                <th className="pb-3 px-6">Status</th>
                <th className="pb-3 px-6">Connectivity</th>
                <th className="pb-3 px-6">Radius</th>
                <th className="pb-3 px-6">Service Plan</th>
                <th className="pb-3 px-6">Physical Address</th>
              </tr>
            </thead>
            <tbody className="divide-y dark:divide-slate-800">
              {paginatedData.length > 0 ? paginatedData.map((customer, index) => {
                const isOnline = !!customer.isOnline;
                return (
                  <tr 
                    key={customer.id} 
                    onClick={() => navigate(`/crm/customers/${customer.id}`)}
                    className={`group hover:bg-gray-100 dark:hover:bg-slate-800/40 transition-all cursor-pointer ${index % 2 === 0 ? 'bg-gray-50 dark:bg-slate-800/20' : 'bg-white dark:bg-slate-900'}`}
                  >
                    <td className="py-4 px-6">
                      <div className="flex items-center gap-3">
                        <div className="relative">
                          <div className="w-10 h-10 rounded-full bg-blue-100 dark:bg-blue-900/30 text-blue-600 flex items-center justify-center font-bold text-base flex-shrink-0">
                            {customer.firstName?.charAt(0) || '?'}
                          </div>
                          {
                            isPolling ? (
                              <span className="absolute -bottom-0.5 -right-0.5 w-2.5 h-2.5 border-2 border-blue-400/30 border-t-blue-400 rounded-full animate-spin"></span>
                            ) : (
                              <div className={`absolute -bottom-0.5 -right-0.5 w-3 h-3 rounded-full border-2 border-white dark:border-slate-900 ${isOnline ? 'bg-green-500' : 'bg-red-300'}`}></div>
                            )
                          }
                        </div>
                        <div>
                          <div className="flex items-center gap-2">
                             <p className="font-bold text-gray-900 dark:text-gray-100">{customer.firstName} {customer.lastName}</p>
                             {customer.parentId && (
                                <span className="text-[9px] bg-purple-100 text-purple-600 dark:bg-purple-900/30 px-2 py-0.5 rounded-full font-black uppercase">Child</span>
                             )}
                          </div>
                          <p className="text-xs text-gray-500">{customer.phone}</p>
                        </div>
                      </div>
                    </td>
                    <td className="py-4 px-6">
                      <Badge variant={customer.status}>{customer.status}</Badge>
                    </td>
                    <td className="py-4 px-6">
                      <div className="flex flex-col">
                        { isPolling ? (
                          <div className="flex items-center gap-1.5">
                            <span className="w-2.5 h-2.5 border-2 border-blue-400/30 border-t-blue-400 rounded-full animate-spin"></span>
                            <span className="text-[10px] text-blue-400 font-medium">Syncing...</span>
                          </div>
                        ) : isOnline ? (
                          <span className="text-[10px] text-green-500 font-bold flex items-center gap-1">
                            <span className="w-1 h-1 bg-green-500 rounded-full animate-pulse"></span>
                            Online
                          </span>
                        ) : (
                          <span className="text-[10px] text-red-400 font-medium italic">Offline</span>
                        )}
                      </div>
                    </td>
                    <td className="py-4 px-6">
                      <div className="space-y-1">
                        <div className="flex items-center gap-2">
                          <span className="text-[9px] font-bold text-gray-400 uppercase">User:</span>
                          <code className="text-xs font-mono font-semibold text-gray-700 dark:text-gray-300">{customer.radiusUsername}</code>
                        </div>
                        <div className="flex items-center gap-2">
                          <span className="text-[9px] font-bold text-gray-400 uppercase">Pass:</span>
                          <code className="text-xs font-mono font-semibold text-gray-700 dark:text-gray-300">{customer.radiusPassword}</code>
                        </div>
                      </div>
                    </td>
                    <td className="py-4 px-6">
                      <div>
                        <p className="text-xs font-bold text-blue-600 dark:text-blue-400">{customer.package?.name}</p>
                        <p className="text-[10px] text-gray-400">Exp: {new Date(customer.expiryDate).toDateString()}</p>
                      </div>
                    </td>
                    <td className="py-4 px-6">
                      <p className="text-xs text-gray-600 dark:text-gray-400 font-medium">
                        {customer.houseNo && `${customer.houseNo}, `}{customer.apartment}
                        <br  />
                        <span className="text-gray-400 font-bold uppercase text-[9px] tracking-wider">{getLocationText(customer.location)}</span>
                      </p>
                    </td>
                  </tr>
                );
              }) : (
                <tr>
                  <td colSpan={6} className="py-20 text-center text-gray-400 italic">No subscribers found matching your criteria. Try adjusting your filters.</td>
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

      <CustomerModal 
        isOpen={isCustomerModalOpen}
        onClose={() => setIsCustomerModalOpen(false)}
        setIsCustomerModalOpen={setIsCustomerModalOpen}
        editingCustomer={editingCustomer}
        setEditingCustomer={setEditingCustomer}
        customers={ customers}
      />

      <BulkSmsModal
        isBulkSmsOpen={isBulkSmsOpen}
        setIsBulkSmsOpen={setIsBulkSmsOpen}
        filteredCustomers={filteredCustomers}
        totalCustomers={customers.length}
        activeFilters={filters}
        packages={packages}
        sites={sites}
      />

      <BulkExpiryDateModal
        isBulkExpiryDateOpen={isBulkExpiryDateOpen}
        setIsBulkExpiryDateOpen={setIsBulkExpiryDateOpen}
        filteredCustomers={filteredCustomers}
        totalCustomers={customers.length}
        activeFilters={filters}
        packages={packages}
        sites={sites}
        onSuccess={fetchCustomers}
      />

      {/* Import customers */}
      <Modal
        isOpen={isUploadConfigModalOpen}
        onClose={() => {
          if (isUploading) return;
          setIsUploadConfigModalOpen(false);
          resetUploadConfig();
        }}
        title="Import Customers"
        maxWidth="max-w-md"
      >
        <div className="space-y-4">
          <p className="text-sm text-gray-600 dark:text-gray-400">
            Choose defaults for this CSV import. Missing location values will use the fallback location below.
          </p>

          <div className="space-y-1">
            <label className="text-xs font-bold text-gray-600 dark:text-gray-300">Package for Imported Customers</label>
            <select
              value={uploadPackageId}
              onChange={(e) => setUploadPackageId(e.target.value)}
              disabled={isUploading}
              className="w-full bg-white dark:bg-slate-800 border border-gray-200 dark:border-slate-700 rounded-xl text-sm p-2.5 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white"
            >
              {packages.map(pkg => (
                <option key={pkg.id} value={pkg.id}>{pkg.name}</option>
              ))}
            </select>
          </div>

          <div className="space-y-1">
            <label className="text-xs font-bold text-gray-600 dark:text-gray-300">Fallback Location (optional)</label>
            <input
              type="text"
              value={uploadFallbackLocation}
              onChange={(e) => setUploadFallbackLocation(e.target.value)}
              disabled={isUploading}
              placeholder="Used when CSV location is empty"
              className="w-full bg-white dark:bg-slate-800 border border-gray-200 dark:border-slate-700 rounded-xl text-sm p-2.5 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white"
            />
          </div>

          <div className="flex gap-3 pt-2">
            <button
              onClick={() => {
                setIsUploadConfigModalOpen(false);
                resetUploadConfig();
              }}
              disabled={isUploading}
              className="flex-1 px-4 py-2.5 rounded-lg border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800 font-bold text-sm transition-all disabled:opacity-50"
            >
              Cancel
            </button>
            <button
              onClick={handleStartUpload}
              disabled={isUploading || !uploadPackageId}
              className="flex-1 px-4 py-2.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white font-bold text-sm transition-all active:scale-95 disabled:opacity-60"
            >
              {isUploading ? `Uploading... ${uploadProgress}%` : 'Start Upload'}
            </button>
          </div>
        </div>
      </Modal>

      {/* Delete All Customers Modal */}
      <Modal
        isOpen={isDeleteAllModalOpen}
        onClose={() => !isDeletingAll && setIsDeleteAllModalOpen(false)}
        title="Delete All Customers"
        maxWidth="max-w-sm"
      >
        <div className="space-y-4">
          {isDeletingAll ? (
            <>
              <div className="text-center">
                <p className="text-sm text-gray-600 dark:text-gray-400 mb-4">
                  Deleting {customers.length} customer{customers.length !== 1 ? 's' : ''}...
                </p>
                <div className="w-full bg-gray-200 dark:bg-gray-700 rounded-full h-2 mb-2">
                  <div
                    className="bg-blue-600 h-2 rounded-full transition-all duration-300"
                    style={{ width: `${deleteAllProgress}%` }}
                  ></div>
                </div>
                <p className="text-xs text-gray-500 mt-2">{deleteAllProgress}%</p>
              </div>
            </>
          ) : (
            <>
              <p className="text-sm text-gray-600 dark:text-gray-400">
                You are about to <span className="font-bold text-red-600">permanently delete</span> all {customers.length} customer{customers.length !== 1 ? 's' : ''} in your organization.
              </p>
              <p className="text-xs text-gray-500 dark:text-gray-500">
                This action cannot be undone.
              </p>
              <div className="flex gap-3 pt-4">
                <button
                  onClick={() => setIsDeleteAllModalOpen(false)}
                  className="flex-1 px-4 py-2.5 rounded-lg border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800 font-bold text-sm transition-all"
                >
                  Cancel
                </button>
                <button
                  onClick={handleDeleteAllCustomers}
                  className="flex-1 px-4 py-2.5 rounded-lg bg-red-600 hover:bg-red-700 text-white font-bold text-sm transition-all active:scale-95"
                >
                  Delete All
                </button>
              </div>
            </>
          )}
        </div>
      </Modal>
    </div>
  );
};
