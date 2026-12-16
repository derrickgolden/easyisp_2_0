
export enum Priority {
  LOW = 'low',
  MEDIUM = 'medium',
  HIGH = 'high',
  CRITICAL = 'critical'
}

export enum TicketStatus {
  OPEN = 'open',
  IN_PROGRESS = 'in-progress',
  CLOSED = 'closed'
}

export interface Site {
  id: string;
  name: string;
  location: string;
  routers_count: number;
  status: 'online' | 'offline';
  ip_address: string;
  backup_ip_address?: string;
  mikrotik_username?: string;
  mikrotik_password?: string;
  mikrotik_port?: number;
  notify_on_down: boolean;
  last_seen?: string;
}

export interface Permission {
  id: string;
  name: string;
  description: string;
  group: 'network' | 'billing' | 'crm' | 'system';
}

export interface Role {
  id: string;
  name: string;
  permissions: string[]; // Permission names
}

export interface AdminUser {
  id: string;
  name: string;
  email: string;
  companyAcronym?: string;
  phone: string;
  password?: string; // Optional for edit, usually required for create
  role_id: string; // References Role id
  status: 'Active' | 'Inactive';
  last_login: string;
  isSuperAdmin: boolean; // Flag to indicate if this admin has super admin privileges
  role?: Role; // Optional role details from auth response
}

export interface Package {
  id: string;
  name: string;
  speed_up: string;
  speed_down: string;
  price: number;
  validity: number;
  validity_type: 'days' | 'months' | 'hours' | 'minutes';
  type: 'time' | 'data';
  queue_type: 'fifo' | 'pcq' | 'sfq' | 'custom';
  // Burst configuration
  burst_limit_up?: string;
  burst_limit_down?: string;
  burst_threshold_up?: string;
  burst_threshold_down?: string;
  burst_time?: string;
  priority?: number; // 1-8
  min_limit_up?: string;
  min_limit_down?: string;
  max_connections?: number;
}

export interface RadiusLog {
  id: string;
  type: string;
  timestamp: string;
  status: string;
  passwordUsed: string;
}

export interface Customer {
  id: string;
  firstName: string;
  lastName: string;
  email: string;
  phone: string;
  houseNo: string;
  apartment: string;
  location: string;
  connectionType: 'PPPoE' | 'Static IP' | 'DHCP'| 'Hotspot';
  packageId: string;
  customPackagePrice?: number | null;
  effectivePackagePrice?: number;
  siteId?: string; // Linked network site
  installationFee: number;
  status: 'active' | 'expired' | 'suspended' | 'blacklisted';
  expiryDate: string;
  extensionDate?: string;
  balance: number;
  nasIpAddress?: string; // NAS IP for online status checks
  createdAt: string;
  // Radius Credentials
  radiusUsername?: string;
  radiusPassword?: string;
  // Network Status Details
  ipAddress?: string;
  voucher?: string; // Hotspot voucher code
  macAddress?: string;
  deviceType?: string;
  isOnline?: boolean;
  onlineStatus?: 'online' | 'offline' | string;
  // Connection Logs
  radiusLogs?: RadiusLog[];
  // Hierarchy
  parentId?: string; // If set, this is a child account
  isIndependent?: boolean; // If true, sub-account does not depend on parent billing
  package?: Package; // Loaded package details
  subAccounts?: Customer[]; // Loaded sub-accounts
  parent?: Customer; // Loaded parent account

  // hotspot-specific fields
  hostName?: string | null;
  deviceName?: string | null;
  browserName?: string | null;
  activatedAt?: string | null;
  lastSeenAt?: string | null;
  site: { id: string; name: string }
}

export interface HotspotRadiusLog {
  id: number;
  time: string;
  exact_time: string;
  reply: string;
  password_attempted: string;
  status_label: string;
  is_success: boolean;
}

export interface HotspotRadiusSession {
  radacctid: number;
  acctsessionid: string;
  acctuniqueid: string;
  username: string;
  realm: string;
  nasipaddress: string;
  nasportid: string;
  nasporttype: string;
  acctstarttime: string;
  acctupdatetime: string | null;
  acctstoptime: string | null;
  acctinterval: number | null;
  acctsessiontime: number | null;
  acctauthentic: string;
  connectinfo_start: string;
  connectinfo_stop: string;
  acctinputoctets: number;
  acctoutputoctets: number;
  calledstationid: string;
  callingstationid: string;
  acctterminatecause: string;
  servicetype: string;
  framedprotocol: string;
  framedipaddress: string;
  framedipv6address: string;
  framedipv6prefix: string;
  framedinterfaceid: string;
  delegatedipv6prefix: string;
  class: string | null;
}

export interface HotspotRadiusLogs {
  current_page: number;
  data: HotspotRadiusLog[];
  first_page_url: string;
  from: number | null;
  last_page: number;
  last_page_url: string;
  next_page_url: string | null;
  path: string;
  per_page: number;
  prev_page_url: string | null;
  to: number | null;
  total: number;
}

export interface TechnicalSpecs {
  radius_user_exists?: boolean;
  is_online: boolean;
  uptime: string;
  last_uptime: string;
  start_time: string | null;
  framed_ip: string;
  nas_ip_address: string;
  calling_station_id: string;
  device_vendor: string;
  logs: HotspotRadiusLogs;
  sessions: HotspotRadiusSession[];
}

export interface HotspotCustomerDevice {
  id: number;
  current_mac: string | null;
  previous_mac: string | null;
  last_seen_at: string | null;
  is_online: number;
  online_status: 'online' | 'offline';
}

export interface Payment {
  id: string;
  subscriberId: string;
  mpesaCode: string;
  amount: number;
  billRef: string;
  phone: string;
  firstName: string;
  lastName: string;
  customerFirstName?: string;
  customerLastName?: string;
  senderName?: string;
  timestamp: string;
  status: 'completed' | 'pending' | 'reversed' | 'paid';
}

export interface HotspotPayment {
  id: string;
  phone: string;
  mac_address?: string | null;
  ip_address?: string | null;
  amount: number;
  account_reference?: string | null;
  checkout_request_id?: string | null;
  mpesa_receipt?: string | null;
  status: 'pending' | 'paid' | 'failed' | 'expired';
  created_at?: string | null;
  updated_at?: string | null;
  expires_at?: string | null;
}

export interface HotspotPaymentsStats {
  completed_count: number;
  pending_count: number;
  completed_total: number;
  pending_total: number;
}

export interface HotspotPaymentsPageResponse {
  data: HotspotPayment[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  stats: HotspotPaymentsStats;
}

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

export const isFinancialReport = (value: unknown): value is FinancialReport => {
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

export interface Lead {
  id: string;
  name: string;
  phone: string;
  email?: string;
  address?: string;
  status: 'new' | 'contacted' | 'survey' | 'converted' | 'lost';
  notes?: string;
  created_at: string;
  updated_at?: string;
}

export interface Template {
  id: string;
  name: string;
  content: string;
  category: 'Billing' | 'SMS' | 'Email' | 'WhatsApp' | 'System';
  isDefault?: boolean;
}

export interface Ticket {
  id: string;
  customer_id?: string; // Optional for general tickets
  customer_name?: string; // Optional for general tickets
  subject: string;
  description: string;
  priority: Priority;
  status: TicketStatus;
  created_at: string;
}

export interface Transaction {
  id: string;
  customer_id: string;
  customer_name: string;
  amount: number;
  type: 'credit' | 'debit';
  category: 'Service Fee' | 'Deposit' | 'Refund' | 'Adjustment';
  method: 'M-Pesa' | 'Wallet' | 'Cash' | 'Bank';
  description: string;
  date: string;
  balance_before: number;
  balance_after: number;
  reference_id?: string;
}

export interface InvoiceItem {
  description: string;
  amount: number;
}

export interface Invoice {
  id: string;
  invoice_number: string;
  customer_id: string;
  customer_name: string;
  items: InvoiceItem[];
  subtotal: number;
  tax: number;
  total: number;
  issue_date: string;
  due_date: string;
  status: 'paid' | 'unpaid' | 'overdue';
}

export interface ExpenseCategory {
  id: string;
  name: string;
}

export interface Expense {
  id: string;
  description: string;
  amount: number;
  category: string; // Changed to string to allow dynamic categories
  date: string;
  payment_method: string;
  reference_no?: string;
}

