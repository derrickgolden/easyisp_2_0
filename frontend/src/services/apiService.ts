// API Configuration
import axios, { AxiosInstance, AxiosError } from 'axios';
import { get } from 'node:http';
import type { HotspotCustomerDevice, TechnicalSpecs } from '../types';

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL || "/api";
// const API_BASE_URL = 'https://isp.easytech.africa/api';

export interface ApiResponse<T> {
  message?: string;
  data?: T;
  errors?: Record<string, string[]>;
  user?: T;
  token?: string;
  [key: string]: any;
}

export class ApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public errors?: Record<string, string[]>
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

const sleep = (ms: number) => new Promise(resolve => setTimeout(resolve, ms));

const retryOnRateLimit = async <T>(
  operation: () => Promise<T>,
  options: { maxAttempts?: number; baseDelayMs?: number } = {}
): Promise<T> => {
  const maxAttempts = options.maxAttempts ?? 4;
  const baseDelayMs = options.baseDelayMs ?? 400;

  for (let attempt = 1; attempt <= maxAttempts; attempt++) {
    try {
      return await operation();
    } catch (error: any) {
      const status = error?.status;
      const isLastAttempt = attempt === maxAttempts;

      if (status !== 429 || isLastAttempt) {
        throw error;
      }

      const delay = baseDelayMs * (2 ** (attempt - 1));
      await sleep(delay);
    }
  }

  throw new Error('Rate limit retry failed unexpectedly');
};

let authToken: string | null = null;
let tokenExpiration: number | null = null;
let onUnauthorized: (() => void) | null = null;
let isLoggingOut = false;

export const setOnUnauthorizedCallback = (callback: () => void) => {
  onUnauthorized = callback;
};

export const setIsLoggingOut = (value: boolean) => {
  isLoggingOut = value;
};

export const setAuthToken = (token: string | null) => {
  authToken = token;
  if (token) {
    // Token expires in 6 hours (matches backend Sanctum config)
    tokenExpiration = Date.now() + (6 * 60 * 60 * 1000);
    localStorage.setItem('auth_token', token);
    localStorage.setItem('auth_token_expiration', tokenExpiration.toString());
    axiosInstance.defaults.headers.common['Authorization'] = `Bearer ${token}`;
  } else {
    tokenExpiration = null;
    localStorage.removeItem('auth_token');
    localStorage.removeItem('auth_token_expiration');
    delete axiosInstance.defaults.headers.common['Authorization'];
  }
};

export const getAuthToken = () => {
  if (!authToken) {
    authToken = localStorage.getItem('auth_token');
    const expiration = localStorage.getItem('auth_token_expiration');
    if (expiration) {
      tokenExpiration = parseInt(expiration);
    }
  }
  return authToken;
};

export const isTokenExpired = () => {
  const token = getAuthToken();
  if (!token) return true; // No token means expired
  if (!tokenExpiration) return true; // No expiration time means expired
  return Date.now() > tokenExpiration;
};

const axiosInstance: AxiosInstance = axios.create({
  baseURL: API_BASE_URL,
  headers: {
    'Content-Type': 'application/json',
  },
});

// Add token to requests if available
axiosInstance.interceptors.request.use((config) => {
  const token = getAuthToken();
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  return config;
});

// Handle errors globally
axiosInstance.interceptors.response.use(
  (response) => response,
  (error: AxiosError) => {
    const status = error.response?.status || 0;
    const data = error.response?.data as any;
    const errorMessage = data?.message || data?.error || error.message || `HTTP ${status}`;

    // If token is expired (401), clear it and trigger logout (only once)
    if (status === 401 && !isLoggingOut) {
      isLoggingOut = true;
      setAuthToken(null);
      if (onUnauthorized) {
        onUnauthorized();
      }
    }

    throw new ApiError(status, errorMessage, data?.errors);
  }
);

// Auth Endpoints
export const authApi = {
  register: async (organizationName: string, name: string, email: string, password: string) => {
    const response = await axiosInstance.post('/auth/register', {
      organization_name: organizationName,
      name,
      email,
      password,
      password_confirmation: password,
    });
    const data = response.data as { user: any; role?: any; token: string };
    if (data.token) {
      setAuthToken(data.token);
    }
    return data;
  },

  login: async (email: string, password: string, companyAcronym?: string) => {
    const payload: Record<string, string> = { email, password };
    if (companyAcronym && companyAcronym.trim()) {
      payload.companyAcronym = companyAcronym.trim();
    }

    const response = await axiosInstance.post('/auth/login', payload);
    const data = response.data as {
      user: any;
      role?: any;
      organization?: { id: string; name: string; acronym: string };
      license_billing?: {
        status: 'billed' | 'paid';
        total_amount: number;
        snapshot_month: string | null;
        has_pending_payment: boolean;
      } | null;
      token: string;
    };
    if (data.token) {
      setAuthToken(data.token);
    }
    return data;
  },

  logout: async () => {
    try {
      console.log("ApiService: Logging out...");
      await axiosInstance.post('/auth/logout');
      console.log("ApiService: Logged out...");
    } finally {
      setAuthToken(null);
    }
  },

  me: async () => {
    const response = await axiosInstance.get('/auth/me');
    return response.data as { user: any; role?: any };
  },
};

// Users Endpoints
export const usersApi = {
  getAll: async (page = 1) => {
    const response = await axiosInstance.get(`/users?page=${page}`);
    return response.data;
  },

  create: async (userData: any) => {
    const response = await axiosInstance.post('/users', userData);
    return response.data;
  },

  update: async (id: string, userData: any) => {
    const response = await axiosInstance.put(`/users/${id}`, userData);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/users/${id}`);
    return response.data;
  },
};

// Roles Endpoints
export const rolesApi = {
  getAll: async (page = 1) => {
    const response = await axiosInstance.get(`/roles?page=${page}`);
    return response.data;
  },

  create: async (roleData: any) => {
    const response = await axiosInstance.post('/roles', roleData);
    return response.data;
  },

  update: async (id: string, roleData: any) => {
    const response = await axiosInstance.put(`/roles/${id}`, roleData);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/roles/${id}`);
    return response.data;
  },

  getPermissions: async () => {
    const response = await axiosInstance.get('/permissions');
    return response.data;
  },
};

// Customers Endpoints
export const customersApi = {
  getAll: async (page = 1) => {
    const response = await axiosInstance.get(`/customers?page=${page}`);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/customers/${id}`);
    return response.data;
  },

  create: async (customerData: any) => {
    const response = await axiosInstance.post('/customers', customerData);
    return response.data;
  },

  update: async (id: string, customerData: any) => {
    const response = await axiosInstance.put(`/customers/${id}`, customerData);
    return response.data;
  },

  bulkUpdateExpiry: async (customerIds: string[], hours: number) => {
    const response = await axiosInstance.post('/customers/bulk-expiry', {
      customer_ids: customerIds,
      hours,
    });
    return response.data;
  },

  delete: async (id: string) => {
    const response = await retryOnRateLimit(() => axiosInstance.delete(`/customers/${id}`), {
      maxAttempts: 4,
      baseDelayMs: 500,
    });
    return response.data;
  },

  getRadiusStatus: async (id: string) => {
    const response = await axiosInstance.get(`/customers/${id}/radius-status`);
    return response.data;
  },

  getWithRelations: async (id: string) => {
    const response = await axiosInstance.get(`/customers/${id}/with-relations`);
    return response.data;
  },

  syncToRadius: async (id: string) => {
    const response = await axiosInstance.post(`/customers/${id}/sync-radius`);
    return response.data;
  },

  syncAllToRadius: async () => {
    const response = await axiosInstance.post('/customers/sync-all-radius');
    return response.data;
  },

  getTechnicalSpecs: async (id: string): Promise<TechnicalSpecs> => {
    const response = await axiosInstance.get(`/customers/${id}/technical-specs`);
    return response.data;
  },

  resetMacBinding: async (id: string) => {
    const response = await axiosInstance.post(`/customers/${id}/reset-mac-binding`);
    return response.data;
  },

  pauseSubscription: async (id: string) => {
    const response = await axiosInstance.post(`/customers/${id}/pause-subscription`);
    return response.data;
  },

  resumeSubscription: async (id: string) => {
    const response = await axiosInstance.post(`/customers/${id}/resume-subscription`);
    return response.data;
  },

  getUserTraffic: async (username: string, nasIpAddress?: string) => {
    const params = new URLSearchParams({
      username,
    });

    if (nasIpAddress) {
      params.append('nas_ip_address', nasIpAddress);
    }
    const response = await axiosInstance.get(`/mikrotik/user-traffic?${params.toString()}`);
    return response.data;
  },
};

// Packages Endpoints
export const packagesApi = {
  getAll: async () => {
    const response = await axiosInstance.get(`/packages`);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/packages/${id}`);
    return response.data;
  },

  create: async (packageData: any) => {
    const response = await axiosInstance.post('/packages', packageData);
    return response.data;
  },

  update: async (id: string, packageData: any) => {
    const response = await axiosInstance.put(`/packages/${id}`, packageData);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/packages/${id}`);
    return response.data;
  },
};

export const hotspotPackagesApi = {
  getAll: async () => {
    const response = await axiosInstance.get(`/hotspot-packages`);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/hotspot-packages/${id}`);
    return response.data;
  },

  create: async (packageData: any) => {
    const response = await axiosInstance.post('/hotspot-packages', packageData);
    return response.data;
  },

  update: async (id: string, packageData: any) => {
    const response = await axiosInstance.put(`/hotspot-packages/${id}`, packageData);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/hotspot-packages/${id}`);
    return response.data;
  },
};

export const hotspotCustomersApi = {
  getAll: async (params: {
    page?: number;
    perPage?: number;
    search?: string;
    status?: string;
    onlineStatus?: string;
    siteId?: string;
    packageId?: string;
  } = {}) => {
    const response = await axiosInstance.get('/hotspot-customers', {
      params: {
        page: params.page ?? 1,
        per_page: params.perPage,
        search: params.search,
        status: params.status,
        online_status: params.onlineStatus,
        site_id: params.siteId,
        package_id: params.packageId,
      },
    });
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/hotspot-customers/${id}`);
    return response.data;
  },

  getWithRelations: async (id: string) => {
    const response = await axiosInstance.get(`/hotspot-customers/${id}/with-relations`);
    return response.data;
  },

  create: async (customerData: any) => {
    const response = await axiosInstance.post('/hotspot-customers', customerData);
    return response.data;
  },

  update: async (id: string, customerData: any) => {
    const response = await axiosInstance.put(`/hotspot-customers/${id}`, customerData);
    return response.data;
  },

  pauseSubscription: async (id: string) => {
    const response = await axiosInstance.post(`/hotspot-customers/${id}/pause-subscription`);
    return response.data;
  },

  resumeSubscription: async (id: string) => {
    const response = await axiosInstance.post(`/hotspot-customers/${id}/resume-subscription`);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await retryOnRateLimit(() => axiosInstance.delete(`/hotspot-customers/${id}`), {
      maxAttempts: 4,
      baseDelayMs: 500,
    });
    return response.data;
  },

  getTechnicalSpecs: async (id: string, username: string): Promise<TechnicalSpecs> => {
    const response = await axiosInstance.get(`/hotspot-customers/${id}/technical-specs`, {
      params: {
        username,
      },
    });
    return response.data;
  },

  getDevices: async (id: string): Promise<{ data: HotspotCustomerDevice[] }> => {
    const response = await axiosInstance.get(`/hotspot-customers/${id}/devices`);
    return response.data;
  },

  refreshSession: async (id: string, macAddresses: string[]) => {
    const response = await axiosInstance.post(`/hotspot-customers/${id}/refresh-session`, { macAddresses });
    return response.data;
  },

  revokeSession: async (id: string, macAddress: string) => {
    const response = await axiosInstance.post(`/hotspot-customers/${id}/revoke-session`, {
      mac_address: macAddress,
    });
    return response.data;
  },
};

// Sites Endpoints
export const sitesApi = {
  getAll: async (page = 1) => {
    const response = await axiosInstance.get(`/sites?page=${page}`);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/sites/${id}`);
    return response.data;
  },

  getIpam: async (id: string) => {
    const response = await axiosInstance.get(`/sites/${id}/ipam`);
    return response.data;
  },

  create: async (siteData: any) => {
    const response = await axiosInstance.post('/sites', siteData);
    return response.data;
  },

  update: async (id: string, siteData: any) => {
    const response = await axiosInstance.put(`/sites/${id}`, siteData);
    return response.data;
  },

  downloadHotspotHtml: async (siteId: string)=> {
    const response = await axiosInstance.get(`/sites/${siteId}/hotspot-template`, {responseType: 'blob',});
    return response.data;
  },

  reboot: async (id: string) => {
    const response = await axiosInstance.post(`/sites/${id}/reboot`);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/sites/${id}`);
    return response.data;
  },
};

// Payments Endpoints
export interface ReportCustomer {
  id: string;
  firstName: string;
  lastName: string;
  phone: string;
  packageId: string;
  status: 'active' | 'expired' | 'suspended' | 'blacklisted';
  balance: number;
}

export interface FinancialReport {
  revenue: {
    total: number;
    count: number;
  };
  expenses: {
    total: number;
    count: number;
    by_category: Array<{
      category: string;
      total: number;
      count: number;
    }>;
  };
  expected_earnings: number;
  balances: {
    arrears: {
      total: number;
      count: number;
      customers: ReportCustomer[];
    };
    surplus: {
      total: number;
      count: number;
      customers: ReportCustomer[];
    };
  };
  packages: Array<{
    id: string;
    name: string;
    count: number;
    percentage: number;
    revenue: number;
  }>;
}

const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null;

const isFiniteNumber = (value: unknown): value is number =>
  typeof value === 'number' && Number.isFinite(value);

const isReportCustomer = (value: unknown): value is ReportCustomer => {
  if (!isRecord(value)) return false;

  return typeof value.id === 'string'
    && typeof value.firstName === 'string'
    && typeof value.lastName === 'string'
    && typeof value.phone === 'string'
    && typeof value.packageId === 'string'
    && ['active', 'expired', 'suspended', 'blacklisted'].includes(String(value.status))
    && isFiniteNumber(value.balance);
};

const isFinancialReport = (value: unknown): value is FinancialReport => {
  if (!isRecord(value)
    || !isRecord(value.revenue)
    || !isRecord(value.expenses)
    || !isRecord(value.balances)
    || !isRecord(value.balances.arrears)
    || !isRecord(value.balances.surplus)
    || !Array.isArray(value.expenses.by_category)
    || !Array.isArray(value.balances.arrears.customers)
    || !Array.isArray(value.balances.surplus.customers)
    || !Array.isArray(value.packages)
    || !isFiniteNumber(value.revenue.total)
    || !isFiniteNumber(value.revenue.count)
    || !isFiniteNumber(value.expenses.total)
    || !isFiniteNumber(value.expenses.count)
    || !isFiniteNumber(value.expected_earnings)
    || !isFiniteNumber(value.balances.arrears.total)
    || !isFiniteNumber(value.balances.arrears.count)
    || !isFiniteNumber(value.balances.surplus.total)
    || !isFiniteNumber(value.balances.surplus.count)) {
    return false;
  }

  return value.expenses.by_category.every(category =>
    isRecord(category)
    && typeof category.category === 'string'
    && isFiniteNumber(category.total)
    && isFiniteNumber(category.count))
    && value.balances.arrears.customers.every(isReportCustomer)
    && value.balances.surplus.customers.every(isReportCustomer)
    && value.packages.every(pkg =>
      isRecord(pkg)
      && typeof pkg.id === 'string'
      && typeof pkg.name === 'string'
      && isFiniteNumber(pkg.count)
      && isFiniteNumber(pkg.percentage)
      && isFiniteNumber(pkg.revenue));
};

export const reportsApi = {
  getFinancialSummary: async (startDate: string, endDate: string): Promise<FinancialReport> => {
    const response = await axiosInstance.get<unknown>('/reports/financial-summary', {
      params: { start_date: startDate, end_date: endDate },
    });
    const contentType = response.headers['content-type'] ?? '';
    if (typeof response.data === 'string' || contentType.includes('text/html')) {
      throw new ApiError(
        502,
        'The financial report endpoint returned HTML instead of JSON. Deploy the backend report route or check the API URL.'
      );
    }

    const payload = isRecord(response.data) && 'data' in response.data
      ? response.data.data
      : response.data;

    if (!isFinancialReport(payload)) {
      throw new ApiError(502, 'The server returned an invalid financial report.');
    }

    return payload;
  },
};

export const paymentsApi = {
  getAll: async (page = 1, perPage = 15, status?: 'completed' | 'pending') => {
    const response = await axiosInstance.get('/payments', {
      params: { page, per_page: perPage, status },
    });
    return response.data;
  },

  queryDarajaTransactionStatus: async (receipt: string) => {
    const response = await axiosInstance.post<{
      success: boolean;
      status: 'pending';
      receipt: string;
      conversation_id: string;
      message: string;
    }>('/payments/daraja/transaction-status', { receipt });
    return response.data;
  },

  getDarajaTransactionStatusResult: async (conversationId: string) => {
    const response = await axiosInstance.get<{
      status: string;
      receipt?: string;
      conversation_id?: string;
      query_status?: 'pending' | 'completed' | 'failed' | 'unknown';
      transaction_status?: string | null;
      result_description?: string | null;
      result_code?: string | number | null;
    }>(`/payments/daraja/transaction-status/${encodeURIComponent(conversationId)}`);
    return response.data;
  },

  getByCustomer: async (customerId: string) => {
    const response = await axiosInstance.get(`/payments/customer/${customerId}`);
    return response.data;
  },

  getPending: async (page = 1) => {
    const response = await axiosInstance.get(`/payments/pending?page=${page}`);
    return response.data;
  },

  create: async (paymentData: any) => {
    const response = await axiosInstance.post('/payments', paymentData);
    return response.data;
  },

  update: async (id: string, paymentData: any) => {
    const response = await axiosInstance.put(`/payments/${id}`, paymentData);
    return response.data;
  },

  resolvePending: async (paymentId: string, customerId: string) => {
    const response = await axiosInstance.post(`/payments/${paymentId}/resolve`, {
      customer_id: customerId,
    });
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/payments/${id}`);
    return response.data;
  },

  registerC2BUrls: async (data: {
    paybill: string;
    consumer_key: string;
    consumer_secret: string;
    environment?: string;
    confirmation_url?: string;
    validation_url?: string;
  }) => {
    try {
      const response = await axiosInstance.post('/payments/c2b/register-urls', data);
      return response.data;
    } catch (err: any) {
      const responseData = err?.response?.data;
      const message =
        responseData?.message ||
        responseData?.error ||
        (responseData?.errors ? JSON.stringify(responseData.errors) : null) ||
        err?.message ||
        'Failed to register C2B URLs';
      throw new Error(message);
    }
  },

  stkPushPayhero: async (data: { phone: string; amount: number; customer_id?: number | string }) => {
    const normalizeKenyanPhone = (phone: string) => {
      const digits = (phone || '').replace(/\D/g, '');
      if (!digits) return null;

      if (digits.startsWith('0') && digits.length === 10) {
        return `254${digits.slice(1)}`;
      }
      if ((digits.startsWith('7') || digits.startsWith('1')) && digits.length === 9) {
        return `254${digits}`;
      }
      if (/^254(7|1)\d{8}$/.test(digits)) {
        return digits;
      }

      return null;
    };

    const phone = normalizeKenyanPhone(data.phone);

    if (!phone) {
      throw new Error('Invalid phone format. Use 07XXXXXXXX, 7XXXXXXXX, or 2547XXXXXXXX.');
    }

    try {
      const response = await axiosInstance.post('/payments/payhero/stkpush', {
        ...data,
        phone,
      });
      return response.data;
    } catch (err: any) {
      const responseData = err?.response?.data;
      const message =
        responseData?.message ||
        responseData?.error ||
        (responseData?.errors ? JSON.stringify(responseData.errors) : null) ||
        err?.message ||
        'Failed to initiate STK push';
      throw new Error(message);
    }
  },

  stkPushDaraja: async (data: {
    phone: string;
    amount: number;
    account_reference?: string;
    transaction_desc?: string;
    transaction_type?: 'CustomerPayBillOnline' | 'CustomerBuyGoodsOnline';
  }) => {
    const normalizeKenyanPhone = (phone: string) => {
      const digits = (phone || '').replace(/\D/g, '');
      if (!digits) return null;

      if (digits.startsWith('0') && digits.length === 10) {
        return `254${digits.slice(1)}`;
      }
      if ((digits.startsWith('7') || digits.startsWith('1')) && digits.length === 9) {
        return `254${digits}`;
      }
      if (/^254(7|1)\d{8}$/.test(digits)) {
        return digits;
      }

      return null;
    };

    const phone = normalizeKenyanPhone(data.phone);

    if (!phone) {
      throw new Error('Invalid phone format. Use 07XXXXXXXX, 7XXXXXXXX, or 2547XXXXXXXX.');
    }

    try {
      const response = await axiosInstance.post('/payments/daraja/stkpush', {
        ...data,
        phone,
      });
      return response.data;
    } catch (err: any) {
      const responseData = err?.response?.data;
      const message =
        responseData?.message ||
        responseData?.error ||
        (responseData?.errors ? JSON.stringify(responseData.errors) : null) ||
        err?.message ||
        'Failed to initiate Daraja STK push';
      throw new Error(message);
    }
  },

  stkPushKopokopo: async (data: { customer_id: string | number; phone: string; amount: number }) => {
    const normalizeKenyanPhone = (phone: string) => {
      const digits = (phone || '').replace(/\D/g, '');
      if (!digits) return null;

      if (digits.startsWith('0') && digits.length === 10) {
        return `254${digits.slice(1)}`;
      }
      if ((digits.startsWith('7') || digits.startsWith('1')) && digits.length === 9) {
        return `254${digits}`;
      }
      if (/^254(7|1)\d{8}$/.test(digits)) {
        return digits;
      }

      return null;
    };

    const phone = normalizeKenyanPhone(data.phone);

    if (!phone) {
      throw new Error('Invalid phone format. Use 07XXXXXXXX, 7XXXXXXXX, or 2547XXXXXXXX.');
    }

    try {
      const response = await axiosInstance.post('/payments/kopokopo/stkpush', {
        ...data,
        phone,
      });
      return response.data;
    } catch (err: any) {
      const responseData = err?.response?.data;
      const message =
        responseData?.message ||
        responseData?.error ||
        (responseData?.errors ? JSON.stringify(responseData.errors) : null) ||
        err?.message ||
        'Failed to initiate KopoKopo STK push';
      throw new Error(message);
    }
  },
};

export const hotspotPaymentsApi = {
  getAll: async (page = 1) => {
    const response = await axiosInstance.get(`/hotspot-payments?page=${page}`);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/hotspot-payments/${id}`);
    return response.data;
  },

  create: async (paymentData: any) => {
    const response = await axiosInstance.post('/hotspot-payments', paymentData);
    return response.data;
  },

  update: async (id: string, paymentData: any) => {
    const response = await axiosInstance.put(`/hotspot-payments/${id}`, paymentData);
    return response.data;
  },

  getPending: async (page = 1) => {
    const response = await axiosInstance.get(`/hotspot-payments/pending?page=${page}`);
    return response.data;
  },

  resolvePending: async (paymentId: string, customerId: string) => {
    const response = await axiosInstance.post(`/hotspot-payments/${paymentId}/resolve`, {
      customer_id: customerId,
    });
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/hotspot-payments/${id}`);
    return response.data;
  },

  getByCustomerId: async (customerId: string) => {
    const response = await axiosInstance.get(`/hotspot-payments/customer/${customerId}`);
    return response.data;
  },
};

// Transactions Endpoints
export const transactionsApi = {
  getAll: async (page = 1, perPage = 10, search = '') => {
    const query = new URLSearchParams();
    query.append('page', String(page));
    query.append('per_page', String(perPage));
    if (search.trim()) {
      query.append('search', search.trim());
    }

    const response = await axiosInstance.get(`/transactions?${query.toString()}`);
    return response.data;
  },

  getByCustomer: async (customerId: string, page = 1, perPage = 10) => {
    const response = await axiosInstance.get(`/transactions/customer/${customerId}?page=${page}&per_page=${perPage}`);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/transactions/${id}`);
    return response.data;
  },

  create: async (data: {
    customer_id: string;
    amount: number;
    type: 'credit' | 'debit';
    category: string;
    method: string;
    description: string;
  }) => {
    const response = await axiosInstance.post('/transactions', data);
    return response.data;
  },
};

export const hotspotTransactionsApi = {
  getAll: async (page = 1, perPage = 10, search = '') => {
    const query = new URLSearchParams();
    query.append('page', String(page));
    query.append('per_page', String(perPage));
    if (search.trim()) {
      query.append('search', search.trim());
    }

    const response = await axiosInstance.get(`/hotspot-transactions?${query.toString()}`);
    return response.data;
  },

  getByCustomer: async (customerId: string, page = 1, perPage = 10) => {
    const response = await axiosInstance.get(`/hotspot-transactions/customer/${customerId}?page=${page}&per_page=${perPage}`);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/hotspot-transactions/${id}`);
    return response.data;
  },

  create: async (data: {
    customer_id: string;
    amount: number;
    type: 'credit' | 'debit';
    category: string;
    method: string;
    description: string;
  }) => {
    const response = await axiosInstance.post('/hotspot-transactions', data);
    return response.data;
  },
};

// Tickets Endpoints
export const ticketsApi = {
  getAll: async (page = 1) => {
    const response = await axiosInstance.get(`/tickets?page=${page}`);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/tickets/${id}`);
    return response.data;
  },

  getByCustomer: async (customerId: string, page = 1) => {
    const response = await axiosInstance.get(`/tickets/customer/${customerId}?page=${page}`);
    return response.data;
  },

  create: async (ticketData: any) => {
    const response = await axiosInstance.post('/tickets', ticketData);
    return response.data;
  },

  update: async (id: string, ticketData: any) => {
    const response = await axiosInstance.put(`/tickets/${id}`, ticketData);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/tickets/${id}`);
    return response.data;
  },
};

// Organization Endpoints
export const organizationApi = {
  get: async () => {
    const response = await axiosInstance.get('/organization');
    return response.data;
  },

  getLicenseBilling: async (month?: string) => {
    const url = month
      ? `/organization/license-billing?month=${encodeURIComponent(month)}`
      : '/organization/license-billing';
    const response = await axiosInstance.get(url);
    return response.data;
  },

  update: async (data: any) => {
    const response = await axiosInstance.put('/organization', data);
    return response.data;
  },

  uploadLogo: async (formData: FormData) => {
    const response = await axiosInstance.post('/organization/upload-logo', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    });
    return response.data;
  },
  // Payment gateways via dedicated endpoints
  getPaymentGateways: async () => {
    const response = await axiosInstance.get('/organization/payment-gateways');
    return response.data;
  },
  createPaymentGateway: async (data: any) => {
    const response = await axiosInstance.post('/organization/payment-gateways', data);
    return response.data;
  },
};

export interface OltListItem {
  id: string;
  name: string;
  model: string | null;
  ip_address: string | null;
  status: string | null;
  uptime: string | null;
  env_temp: string | null;
  voltage: number | null;
  voltage_read_at: string | null;
  power_state: string | null;
}

export interface OltListResponse {
  provider: 'easytech' | 'smartolt';
  olts: OltListItem[];
}

export interface SmartOltWebhookEvent {
  id: number;
  event_id: string;
  event_type: string;
  payload: Record<string, unknown>;
  processing_status: string;
  error_message: string | null;
  received_at: string;
  processed_at: string | null;
}

export const oltApi = {
  getAll: async (): Promise<OltListResponse> => {
    const response = await axiosInstance.get<OltListResponse>('/olts');
    return response.data;
  },
  refresh: async (): Promise<OltListResponse> => {
    const response = await axiosInstance.post<OltListResponse>('/olts/refresh');
    return response.data;
  },
  getWebhookEvents: async (): Promise<{ events: SmartOltWebhookEvent[] }> => {
    const response = await axiosInstance.get<{ events: SmartOltWebhookEvent[] }>('/smartolt/webhook-events');
    return response.data;
  },
};

export interface OnuListItem {
  id: string;
  external_id: string | null;
  serial_number: string | null;
  name: string;
  onu_type_name: string | null;
  pon_type: string | null;
  gpon_channel: string | null;
  olt_id: string | null;
  olt_name: string | null;
  board: string | null;
  port: string | null;
  onu_number: string | null;
  zone_id: string | null;
  zone_name: string | null;
  address: string | null;
  contact: string | null;
  odb_name: string | null;
  odb_port: string | null;
  vlan: string | null;
  mode: string | null;
  wan_mode: string | null;
  pppoe_username: string | null;
  ip_address: string | null;
  odb_id: string | null;
  status: string | null;
  admin_status: string | null;
  status_changed_at: string | null;
  last_status_change: string | null;
  signal_quality: string | null;
  rx_1310: string | null;
  rx_1490: string | null;
}

export interface OnuListResponse {
  provider: 'easytech' | 'smartolt';
  onus: OnuListItem[];
  unconfigured_count?: number;
}

export interface UnconfiguredOnu {
  id: number;
  serial_number: string | null;
  pon_type: string | null;
  onu_number: string | null;
  port: number | null;
  board: number | null;
  olt_id: string | null;
  onu_type_name: string | null;
  pon_description: string | null;
  last_seen_at: string | null;
  new_location: unknown;
  old_location: unknown;
  event_occurred_at: string | null;
}

export const onuApi = {
  getAll: async (): Promise<OnuListResponse> => {
    const response = await axiosInstance.get<OnuListResponse>('/onus');
    return response.data;
  },
  getUnconfigured: async (): Promise<{ onus: UnconfiguredOnu[] }> => {
    const response = await axiosInstance.get<{ onus?: UnconfiguredOnu[] }>('/onus/unconfigured');
    const onus = response.data?.onus;
    if (!Array.isArray(onus)) {
      throw new Error('Invalid response while loading unconfigured ONUs.');
    }
    return { onus };
  },
  refresh: async (): Promise<OnuListResponse> => {
    const response = await axiosInstance.post<OnuListResponse>('/onus/refresh');
    return response.data;
  },
};

// SMS Endpoints
export const smsApi = {
  send: async (phone: string, message: string, customerId?: number | string) => {
    const response = await axiosInstance.post('/sms/send', {
      phone,
      message,
      customer_id: customerId,
    });
    return response.data;
  },

  sendBulk: async (recipients: Array<{ phone: string; message: string }>) => {
    const response = await axiosInstance.post('/sms/send-bulk', {
      recipients,
    });
    return response.data;
  },

  getLogs: async (customerId: number, perPage: number = 5) => {
    const response = await axiosInstance.get(`/sms/logs?customer_id=${customerId}&per_page=${perPage}`);
    return response.data;
  },
};

// Notification Endpoints
export const notificationsApi = {
  getAll: async () => {
    const response = await axiosInstance.get('/notifications');
    return response.data;
  },
  markAsRead: async (id: string) => {
    const response = await axiosInstance.patch(`/notifications/${id}/read`);
    return response.data;
  },
  markAllAsRead: async () => {
    const response = await axiosInstance.patch('/notifications/read-all');
    return response.data;
  },
};

// WhatsApp Endpoints
export const whatsappApi = {
  send: async (phone: string, message: string, customerId?: number | string) => {
    const response = await axiosInstance.post('/whatsapp/send', {
      phone,
      message,
      customer_id: customerId,
    });
    return response.data;
  },
};

export const emailApi = {
  send: async (customerId: number | string, subject: string, message: string) => {
    const response = await axiosInstance.post('/email/send', {
      customer_id: customerId,
      subject,
      message,
    });
    return response.data;
  },
};

// Dashboard Endpoints
export const dashboardApi = {
  getStats: async (params?: {
    days?: number;
    lostMode?: 'expired' | 'offline' | 'either' | 'both';
  }) => {
    const query = new URLSearchParams();

    if (params?.days) {
      query.append('days', String(params.days));
    }

    if (params?.lostMode) {
      query.append('lost_mode', params.lostMode);
    }

    const queryString = query.toString();
    const url = queryString ? `/dashboard/stats?${queryString}` : '/dashboard/stats';
    const response = await axiosInstance.get(url);
    return response.data;
  },

  getRevenueChart: async (params?: {
    period?: 'monthly' | 'daily';
    days?: number;
    method?: 'mpesa' | 'cash';
  }) => {
    const query = new URLSearchParams();

    if (params?.period) {
      query.append('period', params.period);
    }

    if (params?.days) {
      query.append('days', String(params.days));
    }

    if (params?.method) {
      query.append('method', params.method);
    }

    const queryString = query.toString();
    const url = queryString ? `/dashboard/revenue-chart?${queryString}` : '/dashboard/revenue-chart';
    const response = await axiosInstance.get(url);
    return response.data;
  },
};

// Hotspot Dashboard Endpoints
export const hotspotDashboardApi = {
  getStats: async (params?: {
    days?: number;
    lostMode?: 'expired' | 'offline' | 'either' | 'both';
  }) => {
    const query = new URLSearchParams();

    if (params?.days) {
      query.append('days', String(params.days));
    }

    if (params?.lostMode) {
      query.append('lost_mode', params.lostMode);
    }

    const queryString = query.toString();
    const url = queryString ? `/hotspot-dashboard/stats?${queryString}` : '/hotspot-dashboard/stats';
    const response = await axiosInstance.get(url);
    return response.data;
  },

  getRevenueChart: async (params?: {
    period?: 'monthly' | 'daily';
    days?: number;
    method?: 'mpesa' | 'cash';
  }) => {
    const query = new URLSearchParams();

    if (params?.period) {
      query.append('period', params.period);
    }

    if (params?.days) {
      query.append('days', String(params.days));
    }

    if (params?.method) {
      query.append('method', params.method);
    }

    const queryString = query.toString();
    const url = queryString ? `/hotspot-dashboard/revenue-chart?${queryString}` : '/hotspot-dashboard/revenue-chart';
    const response = await axiosInstance.get(url);
    return response.data;
  },
};

// Leads Endpoints
export const leadsApi = {
  getAll: async (page = 1, perPage = 10, status?: string, search?: string) => {
    let url = `/leads?page=${page}&per_page=${perPage}`;
    if (status && status !== 'all') {
      url += `&status=${status}`;
    }
    if (search) {
      url += `&search=${encodeURIComponent(search)}`;
    }
    const response = await axiosInstance.get(url);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/leads/${id}`);
    return response.data;
  },

  create: async (leadData: any) => {
    const response = await axiosInstance.post('/leads', leadData);
    return response.data;
  },

  update: async (id: string, leadData: any) => {
    const response = await axiosInstance.put(`/leads/${id}`, leadData);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/leads/${id}`);
    return response.data;
  },

  getStats: async () => {
    const response = await axiosInstance.get('/leads-stats');
    return response.data;
  },
};

// Expenses Endpoints
export const expensesApi = {
  getAll: async (page = 1, perPage = 15, category?: string, search?: string, startDate?: string, endDate?: string) => {
    let url = `/expenses?page=${page}&per_page=${perPage}`;
    if (category && category !== 'All') {
      url += `&category=${encodeURIComponent(category)}`;
    }
    if (search) {
      url += `&search=${encodeURIComponent(search)}`;
    }
    if (startDate) {
      url += `&start_date=${startDate}`;
    }
    if (endDate) {
      url += `&end_date=${endDate}`;
    }
    const response = await axiosInstance.get(url);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/expenses/${id}`);
    return response.data;
  },

  create: async (expenseData: any) => {
    const response = await axiosInstance.post('/expenses', expenseData);
    return response.data;
  },

  update: async (id: string, expenseData: any) => {
    const response = await axiosInstance.put(`/expenses/${id}`, expenseData);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/expenses/${id}`);
    return response.data;
  },

  getStats: async (startDate?: string, endDate?: string) => {
    let url = '/expenses/stats';
    const params: string[] = [];
    if (startDate) params.push(`start_date=${startDate}`);
    if (endDate) params.push(`end_date=${endDate}`);
    if (params.length > 0) url += `?${params.join('&')}`;
    const response = await axiosInstance.get(url);
    return response.data;
  },
};

// Invoices Endpoints
export const invoicesApi = {
  getAll: async (page = 1, perPage = 50, search?: string, status?: string, customerId?: string) => {
    let url = `/invoices?page=${page}&per_page=${perPage}`;
    if (search) {
      url += `&search=${encodeURIComponent(search)}`;
    }
    if (status && status !== 'all') {
      url += `&status=${encodeURIComponent(status)}`;
    }
    if (customerId) {
      url += `&customer_id=${encodeURIComponent(customerId)}`;
    }
    const response = await axiosInstance.get(url);
    return response.data;
  },

  getById: async (id: string) => {
    const response = await axiosInstance.get(`/invoices/${id}`);
    return response.data;
  },

  create: async (invoiceData: any) => {
    const response = await axiosInstance.post('/invoices', invoiceData);
    return response.data;
  },

  update: async (id: string, invoiceData: any) => {
    const response = await axiosInstance.put(`/invoices/${id}`, invoiceData);
    return response.data;
  },

  delete: async (id: string) => {
    const response = await axiosInstance.delete(`/invoices/${id}`);
    return response.data;
  },
};