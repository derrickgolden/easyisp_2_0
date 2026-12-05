<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\CustomerRadiusService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use App\Http\Resources\CustomerResource;
use App\Models\Site;
use App\Services\CustomerMessagingService;
use App\Services\SubscriptionService;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class CustomerController extends Controller
{
    protected $radiusService;
    protected $subscriptionService;

    public static function duplicateUsernameConflictResponse(?string $username = null)
    {
        $message = 'This RADIUS username is already in use in your organization.';

        return response()->json([
            'message' => $message,
            'errors' => [
                'radius_username' => [$message],
            ],
        ], 422);
    }
        
    public function __construct(CustomerRadiusService $radiusService, SubscriptionService $subscriptionService)
    {
        $this->middleware('permission:view-customers')->only(['index', 'getByOrganization']);
        $this->middleware('permission:view-customer-details')->only(['show', 'showWithRelations', 'getRadiusStatus']);
        $this->middleware('permission:manage-customers|create-customers')->only(['store', 'update']);
        $this->middleware('permission:delete-customers')->only(['destroy']);
        $this->middleware('permission:manage-subscriptions')->only(['pauseSubscription', 'resumeSubscription']);
        $this->middleware('permission:flash-mac-binding')->only(['resetMacBinding']);

        $this->radiusService = $radiusService;
        $this->subscriptionService = $subscriptionService;
    }

    public function index(Request $request)
    {
        // 1. Get your customers (highly recommend adding ->paginate(50) here)
        $customers = $request->user()->organization->customers()
            ->with(['package:id,name'])
            ->latest()
            ->get();

        $usernames = $customers->pluck('radius_username')->filter()->toArray();
        $organizationSiteIps = Site::where('organization_id', $request->user()->organization_id)
            ->whereNotNull('ip_address')
            ->pluck('ip_address')
            ->map(fn ($ip) => trim((string) $ip))
            ->filter(fn ($ip) => $ip !== '')
            ->unique()
            ->values()
            ->all();

        // 2. Optimized RADIUS Query
        // Only consider the latest sessions that belong to this organization's NAS IPs.
        $latestSessions = \DB::connection('radius')
            ->table('radacct')
            ->whereIn('username', $usernames)
            ->when(!empty($organizationSiteIps), fn ($query) => $query->whereIn('nasipaddress', $organizationSiteIps))
            ->whereIn('radacctid', function($query) use ($usernames, $organizationSiteIps) {
                $query->selectRaw('MAX(radacctid)')
                    ->from('radacct')
                    ->whereIn('username', $usernames)
                    ->when(!empty($organizationSiteIps), fn ($subQuery) => $subQuery->whereIn('nasipaddress', $organizationSiteIps))
                    ->groupBy(['username', 'nasipaddress']);
            })
            ->get(['username', 'nasipaddress', 'acctstoptime'])
            ->keyBy(fn ($session) => $session->username . '|' . ($session->nasipaddress ?? ''));

        // 3. Map status to customers
        $customers->each(function ($customer) use ($latestSessions) {
            $sessionKey = $customer->radius_username . '|' . ($customer->site?->ip_address ?? '');
            $session = $latestSessions->get($sessionKey)
                ?? $latestSessions->first(fn ($item) => $item->username === $customer->radius_username);

            // Logic: Online if session exists AND stop time is null
            $customer->is_online = ($session && is_null($session->acctstoptime)) ? 1 : 0;
            $customer->radius_nas_ip = $session?->nasipaddress;
        });

        return CustomerResource::collection($customers);
    }

    public function showWithRelations(Request $request, $id)
    {
        // Load everything in one go or via lazy-loading
        $customer = Customer::with(['package', 'site', 'parent', 'subAccounts'])
            ->where('organization_id', $request->user()->organization_id)
            ->find($id);

        if (!$customer) {
            return response()->json(['message' => 'Customer not found'], 404);
        }

        return response()->json([
            'customer' => new CustomerResource($customer),
        ]);
    }

    public function technicalSpecs(Request $request, $id)
    {
        return $this->radiusService->getTechnicalSpecs($request, $id, Customer::class);
    }

    public function store(Request $request)
    {
        $orgId = $request->user()->organization_id;
        $isChild = $request->filled('parent_id');

        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            // EMAIL: Unique inside Org ONLY if it's a main account (not a child)
            'email' => [
                'nullable', 'string', 'email',
                !$isChild ? Rule::unique('customers')->where('organization_id', $orgId) : ''
            ],

            // PHONE: Unique inside Org ONLY if it's a main account (not a child)
            'phone' => [
                'required', 'string',
                !$isChild ? Rule::unique('customers')->where('organization_id', $orgId) : ''
            ],
            'location' => 'required|string',
            'apartment' => 'nullable|string',
            'house_no' => 'nullable|string',
            'package_id' => 'required|exists:packages,id',
            'custom_package_price' => 'nullable|numeric|min:0',
            'site_id' => [
                'nullable',
                Rule::exists('sites', 'id')->where(fn ($query) => $query->where('organization_id', $orgId)),
            ],
            'connection_type' => 'sometimes|in:PPPoE,Static IP,DHCP',
            'installation_fee' => 'sometimes|numeric|min:0',
            'balance' => 'sometimes|numeric|min:0',
            'ip_address' => 'nullable|string',
            'mac_address' => 'nullable|string',
            'radius_username' => 'nullable|string|max:255',
            'parent_id' => [
                'nullable',
                Rule::exists('customers', 'id')->where(fn ($query) => $query->where('organization_id', $orgId)),
            ],
            'is_independent' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $inputUsername = trim((string) ($request->input('radius_username') ?? ''));
        if ($inputUsername !== '') {
            $exists = Customer::where('organization_id', $orgId)
                ->whereRaw('LOWER(radius_username) = ?', [mb_strtolower($inputUsername)])
                ->first();

            if ($exists) {
                return self::duplicateUsernameConflictResponse($inputUsername);
            }
        }

        try {
            $customerData = $request->all();

            // Get organization for company acronym
            $organization = \App\Models\Organization::find($request->user()->organization_id);
            
            // Auto-generate RADIUS password
            $radiusPassword = $request->input('radius_password') 
                ?? CustomerRadiusService::generateRadiusPassword();

            // Use radius password as account password if none provided
            $accountPassword = $request->input('password') ?? $radiusPassword;

            // Resolve trial expiry from organization settings (fallback to 30 minutes)
            $settings = $organization->settings ?? [];
            $trialSettings = $settings['general'] ?? [];
            $trialUnit = strtolower($trialSettings['trial_unit'] ?? 'minutes');
            $trialDuration = (int) ($trialSettings['trial_duration'] ?? 0);

            if ($trialDuration <= 0) {
                $trialUnit = 'minutes';
                $trialDuration = 30;
            }

            $defaultExpiry = match ($trialUnit) {
                'days', 'day' => now()->addDays($trialDuration),
                'hours', 'hour' => now()->addHours($trialDuration),
                'minutes', 'minute', 'mins', 'min' => now()->addMinutes($trialDuration),
                default => now()->addMinutes(30),
            };

            // Enforce that parent account belongs to same organization
            if ($request->filled('parent_id')) {
                $parentInOrg = Customer::where('organization_id', $orgId)->find($request->input('parent_id'));
                if (!$parentInOrg) {
                    return response()->json(['errors' => ['parent_id' => ['Selected parent account is invalid.']]], 422);
                }
            }

            // If creating a non-independent child, inherit the parent's expiry date
            $isIndependent = filter_var($request->input('is_independent', false), FILTER_VALIDATE_BOOLEAN);
            if ($isChild && !$isIndependent && !$request->filled('expiry_date')) {
                $parent = Customer::where('organization_id', $orgId)->find($request->input('parent_id'));
                if ($parent && $parent->expiry_date) {
                    $defaultExpiry = $parent->expiry_date;
                }
            }

            // Create customer first with a temporary username to get the ID
            $tempUsername = 'temp_' . uniqid();
            $customer = Customer::create(array_merge($customerData, [
                'organization_id' => $request->user()->organization_id,
                'status' => 'active',
                'radius_username' => $tempUsername,
                'radius_password' => $radiusPassword,
                'expiry_date' => $request->input('expiry_date', $defaultExpiry),
                'password' => Hash::make($accountPassword),
            ]));

            // Keep the configured/generated username as-is. The same username may exist in
            // a different organization; uniqueness is enforced only within the same organization.
            $radiusUsername = $request->input('radius_username')
                ?? CustomerRadiusService::generateRadiusUsername(
                    $customer->id,
                    $organization->acronym ?? null
                );

            $customer->radius_username = $radiusUsername;

            // If expiry is within 1 hour (e.g. trial accounts), pre-stamp the 1-hour warning flag
            // so the cron never fires that SMS for short-lived new accounts.
            $expiryCarbon = Carbon::parse($customer->expiry_date);
            if ($expiryCarbon->diffInMinutes(now(), false) >= -60) {
                $customer->expiry_one_hour_warning_sent_at = now();
            }

            $customer->save();

            // Sync to RADIUS
            $syncResult = $this->radiusService->syncCustomerToRadius($customer);

            // Send registration SMS (non-blocking; service logs failures internally)
            app(CustomerMessagingService::class)->send(
                $customer,
                CustomerMessagingService::TYPE_REGISTRATION,
                [
                    '{Expiry}' => $expiryCarbon->format('M d, Y h:i A'),
                ]
            );

            $customerResource = new CustomerResource($customer);

            return response()->json([
                'message' => 'Customer created successfully',
                'customer' => $customerResource->load('package', 'site'),
                'radius_sync' => $syncResult,
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to create customer',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(Request $request, $id)
    {
        $customer = Customer::where('organization_id', $request->user()->organization_id)->find($id);
        if (!$customer) {
            return response()->json(['message' => 'Customer not found'], 404);
        }

        $customer = new CustomerResource($customer);
        return response()->json($customer->load('package', 'site', 'payments', 'transactions'));
    }

    public function bulkUpdateExpiry(Request $request)
    {
        if (!$request->user()->can('change-expiry')) {
            return response()->json(['message' => 'Unauthorized to change expiry dates'], 403);
        }

        $validator = Validator::make($request->all(), [
            'customer_ids' => ['required', 'array', 'min:1'],
            'customer_ids.*' => ['required', 'integer', 'distinct'],
            'hours' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $customerIds = $validator->validated()['customer_ids'];
        $hours = (int) $validator->validated()['hours'];
        $organizationId = $request->user()->organization_id;

        $updatedCount = DB::transaction(function () use ($customerIds, $hours, $organizationId) {
            $customers = Customer::query()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $customerIds)
                ->get(['id', 'expiry_date']);

            $updated = 0;
            foreach ($customers as $customer) {
                if (!$customer->expiry_date) {
                    continue;
                }

                DB::table('customers')
                    ->where('organization_id', $organizationId)
                    ->where('id', $customer->id)
                    ->update([
                        'expiry_date' => Carbon::parse($customer->expiry_date)
                            ->addHours($hours)
                            ->toDateTimeString(),
                        'expiry_warning_sent_at' => null,
                        'expiry_one_hour_warning_sent_at' => null,
                    ]);
                $updated++;
            }

            return $updated;
        });

        return response()->json([
            'message' => 'Customer expiry dates updated successfully',
            'updated_count' => $updatedCount,
            'skipped_count' => count($customerIds) - $updatedCount,
        ]);
    }

    public function update(Request $request, $id)
    {
        if (($request->has('expiry_date') || $request->has('extension_date')) && !$request->user()->can('change-expiry')) {
            return response()->json(['message' => 'Unauthorized to change expiry dates'], 403);
        }

        if ($request->has('package_id') && !$request->user()->can('change-packages')) {
            return response()->json(['message' => 'Unauthorized to change customer packages'], 403);
        }

        if ($request->has('balance') && !$request->user()->can('adjust-balances')) {
            return response()->json(['message' => 'Unauthorized to adjust customer balances'], 403);
        }

        $customer = Customer::where('organization_id', $request->user()->organization_id)->find($id);
        if (!$customer) {
            return response()->json(['message' => 'Customer not found'], 404);
        }

        $inputUsername = trim((string) ($request->input('radius_username') ?? ''));
        if ($inputUsername !== '') {
            $duplicate = Customer::where('organization_id', $request->user()->organization_id)
                ->whereRaw('LOWER(radius_username) = ?', [mb_strtolower($inputUsername)])
                ->whereKeyNot($customer->id)
                ->first();

            if ($duplicate) {
                return self::duplicateUsernameConflictResponse($inputUsername);
            }
        }

        $validator = Validator::make($request->all(), [
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'sometimes|string|max:255',
            'email' => 'nullable|string|email',
            'phone' => 'sometimes|string',
            'location' => 'sometimes|string',
            'apartment' => 'nullable|string',
            'house_no' => 'nullable|string',
            'package_id' => 'sometimes|exists:packages,id',
            'custom_package_price' => 'nullable|numeric|min:0',
            'site_id' => [
                'nullable',
                Rule::exists('sites', 'id')->where(fn ($query) => $query->where('organization_id', $customer->organization_id)),
            ],
            'connection_type' => 'sometimes|in:PPPoE,Static IP,DHCP',
            'radius_username' => 'sometimes|string|max:255', // Uniqueness handled by conflict resolution logic
            'installation_fee' => 'sometimes|numeric|min:0',
            'status' => 'sometimes|in:active,expired,suspended',
            'expiry_date' => 'sometimes|date',
            'extension_date' => 'nullable|date',
            'balance' => 'sometimes|numeric|min:0',
            'ip_address' => 'nullable|string',
            'mac_address' => 'nullable|string',
            'parent_id' => [
                'nullable',
                Rule::exists('customers', 'id')->where(fn ($query) => $query->where('organization_id', $customer->organization_id)),
            ],
            'is_independent' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $updateData = $request->all();
        $newIndependent = $request->has('is_independent')
            ? filter_var($request->input('is_independent'), FILTER_VALIDATE_BOOLEAN)
            : $customer->is_independent;
        $newParentId = $request->filled('parent_id') ? $request->input('parent_id') : $customer->parent_id;

        if ($customer->is_independent && !$newIndependent && $newParentId) {
            $parent = Customer::where('organization_id', $customer->organization_id)->find($newParentId);
            if ($parent && $parent->expiry_date) {
                $updateData['expiry_date'] = $parent->expiry_date;
                $updateData['extension_date'] = $parent->extension_date;
            }
        }

        $oldUsername = $customer->radius_username;

        $customer->update($updateData);

        // Re-sync to RADIUS if critical fields changed
        if ($customer->wasChanged(['package_id', 'ip_address', 'status', 'radius_password', 'radius_username'])) {
            $syncResult = $this->radiusService->syncCustomerToRadius($customer, $oldUsername);
            if ($syncResult['success']) {
                // Force the router to kick the user so they reconnect with new settings
                $this->radiusService->disconnectCustomer($oldUsername ?? $customer->radius_username, $customer->organization_id);
            }else {
                \Log::error('RADIUS sync failed for customer ' . $customer->id . ': ' . $syncResult['message']);
            }
        }

        if ($customer->wasChanged(['expiry_date', 'extension_date'])) {
                $newExpiry = $this->subscriptionService->getEffectiveExpiryDate($customer);

                $customer->expiry_warning_sent_at = null;
                $customer->expiry_one_hour_warning_sent_at = null;

                if ($newExpiry->isFuture()) {
                    // New expiry is in the future — force active immediately without a full sync.
                    // Running syncSubscription here can race with the cron and misread a near-future
                    // expiry as expired. The cron (isp:check-expirations) manages it from here on.
                    $customer->status = 'active';
                    $customer->save();
                    $this->subscriptionService->applyActiveStatus($customer);
                } else {
                    // Expiry is already in the past — run a full sync (may auto-renew or expire).
                    $customer->save();
                    $this->subscriptionService->syncSubscription($customer);
                }

                // Cascade expiry date to dependent (non-independent) sub-accounts
                $dependentChildren = $customer->subAccounts()->where('is_independent', false)->get();
                foreach ($dependentChildren as $child) {
                    $child->expiry_date = $customer->expiry_date;
                    $child->expiry_warning_sent_at = null;
                    $child->expiry_one_hour_warning_sent_at = null;

                    if ($newExpiry->isFuture()) {
                        $child->status = 'active';
                        $child->save();
                        $this->subscriptionService->applyActiveStatus($child);
                    } else {
                        $child->save();
                        $this->subscriptionService->syncSubscription($child);
                    }
                }
        }

        return response()->json([
            'message' => 'Customer updated successfully',
            'customer' => $customer->load('package', 'site'),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        // Load subAccounts to check for existence
        $customer = Customer::with('subAccounts')
            ->where('organization_id', $request->user()->organization_id)
            ->findOrFail($id);

        // If they have sub-accounts and the admin didn't confirm "cascade"
        if ($customer->subAccounts->count() > 0 && !$request->has('cascade')) {
            return response()->json([
                'message' => 'This account has sub-accounts.',
                'error_code' => 'HAS_SUB_ACCOUNTS',
                'count' => $customer->subAccounts->count()
            ], 422);
        }

        return DB::transaction(function () use ($customer) {
            // 1. Clean up Sub-Accounts first
            foreach ($customer->subAccounts as $subAccount) {
                // Remove from RADIUS
                $this->radiusService->removeCustomerFromRadius($subAccount->radius_username, $subAccount->organization_id);
                $this->radiusService->disconnectCustomer($subAccount->radius_username, $subAccount->organization_id);
                
                // Delete from MySQL
                $subAccount->delete();
            }

            // 2. Clean up the Master Account
            $this->radiusService->removeCustomerFromRadius($customer->radius_username, $customer->organization_id);
            $this->radiusService->disconnectCustomer($customer->radius_username, $customer->organization_id);
            $customer->delete();

            return response()->json(['message' => 'Master and sub-accounts deleted successfully']);
        });
    }

    public function pauseSubscription(Request $request, Customer $customer)
    {
        if ((int) $customer->organization_id !== (int) $request->user()->organization_id) {
            return response()->json(['message' => 'Customer not found'], 404);
        }

        $now = Carbon::now();
        $expiry = Carbon::parse($customer->expiry_date);

        if ($expiry->isFuture()) {
            // Store the remaining seconds
            $customer->paused_seconds_remaining = $now->diffInSeconds($expiry);
        } else {
            $customer->paused_seconds_remaining = 0;
        }

        $customer->status = 'suspended';
        $customer->expiry_date = null; // Clear this so cron doesn't process them
        $customer->save();

        $this->subscriptionService->applySuspendedStatus($customer);

        return response()->json([
            'message' => 'Service paused successfully',
            'customer' => $customer
        ]);
    }

    public function resumeSubscription(Request $request, Customer $customer)
    {
        if ((int) $customer->organization_id !== (int) $request->user()->organization_id) {
            return response()->json(['message' => 'Customer not found'], 404);
        }

        if ($customer->status !== 'suspended') {
            return response()->json([
                'message' => 'Service is not paused',
                'customer' => $customer
            ]);
        }

        $now = Carbon::now();
        
        // Create new expiry based on saved seconds
        if ($customer->paused_seconds_remaining > 0) {
            $customer->expiry_date = $now->addSeconds($customer->paused_seconds_remaining);
            $customer->expiry_warning_sent_at = null; // Reset warning flag for new expiry
            $customer->expiry_one_hour_warning_sent_at = null;
        } else {
            // If they had no time left, resume them as expired so they have to pay
            $customer->expiry_date = $now->subMinute(); 
        }

        $customer->paused_seconds_remaining = 0; // Reset the bucket
        $customer->status = 'active'; // This will be validated by syncSubscription
        $customer->save();

        // Run sync to update RADIUS and disconnect if necessary
        $this->subscriptionService->applyActiveStatus($customer, true);

        return response()->json([
            'message' => 'Service resumed successfully',
            'customer' => $customer
        ]);
    }

    /**
     * Sync a specific customer to RADIUS database
     */
    public function syncToRadius(Request $request, $id)
    {
        $customer = Customer::where('organization_id', $request->user()->organization_id)->find($id);
        if (!$customer) {
            return response()->json(['message' => 'Customer not found'], 404);
        }

        $result = $this->radiusService->syncCustomerToRadius($customer);

        return response()->json($result, $result['success'] ? 200 : 500);
    }

    /**
     * Sync all customers in organization to RADIUS
     */
    public function syncAllToRadius(Request $request)
    {
        $organization_id = $request->user()->organization_id;
        $customers = Customer::where('organization_id', $organization_id)
            ->where('status', 'active')
            ->get();

        $results = [
            'total' => $customers->count(),
            'synced' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        foreach ($customers as $customer) {
            $syncResult = $this->radiusService->syncCustomerToRadius($customer);
            
            if ($syncResult['success']) {
                $results['synced']++;
            } else {
                $results['failed']++;
                $results['errors'][] = [
                    'customer_id' => $customer->id,
                    'username' => $customer->radius_username,
                    'error' => $syncResult['message'],
                ];
            }
        }

        return response()->json($results);
    }

    /**
     * Get RADIUS sync status for a customer
     */
    public function getRadiusStatus(Request $request, $id)
    {
        $customer = Customer::where('organization_id', $request->user()->organization_id)->find($id);
        if (!$customer) {
            return response()->json(['message' => 'Customer not found'], 404);
        }

        // Check if user exists in RADIUS database
        $radiusUser = \DB::connection('radius')
            ->table('radcheck')
            ->where('username', $customer->radius_username)
            ->first();

        $radiusGroups = \DB::connection('radius')
            ->table('radusergroup')
            ->where('username', $customer->radius_username)
            ->get();

        return response()->json([
            'customer_id' => $customer->id,
            'radius_username' => $customer->radius_username,
            'synced' => $radiusUser ? true : false,
            'in_radius_database' => $radiusUser ? true : false,
            'groups' => $radiusGroups->toArray(),
            'message' => $radiusUser ? 'Customer is synced to RADIUS' : 'Customer not found in RADIUS database',
        ]);
    }

    public function getByOrganization(Request $request)
    {
        $customers = Customer::where('organization_id', $request->user()->organization_id)
            ->with('package', 'site');

        return response()->json($customers);
    }

    /**
     * Reset/Flush MAC binding for a customer (remove and re-add to RADIUS)
     */
    public function resetMacBinding(Request $request, $id)
    {
        $customer = Customer::where('organization_id', $request->user()->organization_id)->find($id);
        if (!$customer) {
            return response()->json(['message' => 'Customer not found'], 404);
        }

        try {
            // Remove MAC lock only for this organization
            $this->radiusService->flushMacOnly($customer->radius_username, $customer->organization_id);
            // Disconnect any active sessions for this username
            $this->radiusService->disconnectCustomer($customer->radius_username, $customer->organization_id);
                        
            return response()->json([
                'message' => 'MAC binding reset.',
                'customer_id' => $customer->id,
                'status' => 're-syncing'
            ], 200);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Failed to reset MAC binding',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
