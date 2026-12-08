<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationLicenseSnapshot;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class OrganizationController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:system-settings')->except(['show', 'index', 'licenseBilling', 'licenseBillingById', 'update']);
        $this->middleware('permission:view-templates|manage-templates')->only(['index', 'licenseBilling']);
    }

    public function listAll()
    {
        $organizations = Organization::withCount([
                'sites',
                'customers',
                'customers as active_customer_count' => function ($query) {
                    $query->where('status', 'Active');
                },
            ])
            ->with(['latestLicenseSnapshot'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json(
            $organizations->map(fn (Organization $organization) => $this->organizationPayload($organization))
        );
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'acronym' => 'required|string|max:5|unique:organizations,acronym',
            'subscription_tier' => 'required|in:lite,pro,enterprise',
            'status' => 'sometimes|in:active,suspended',
            'client_type' => 'sometimes|in:PPPoE,Hotspot,DHCP,Both',
            'settings' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $defaultSettings = [
            'theme' => 'dark',
            'language' => 'en',
        ];

        $incomingSettings = $request->input('settings', []);
        $settings = array_merge($defaultSettings, is_array($incomingSettings) ? $incomingSettings : []);

        $organization = Organization::create([
            'name' => $request->input('name'),
            'acronym' => $request->input('acronym'),
            'subscription_tier' => $request->input('subscription_tier'),
            'status' => $request->input('status', 'active'),
            'client_type' => $request->input('client_type', 'Both'),
            'settings' => $settings,
        ]);

        return response()->json([
            'message' => 'Organization created successfully',
            'organization' => $this->organizationPayload($organization),
        ], 201);
    }

    public function index(Request $request)
    {
        $organization = $request->user()->organization;
        return response()->json($this->organizationPayload($organization));
    }

    public function licenseBilling(Request $request)
    {
        $organization = $request->user()->organization;
        $month = $request->input('month');

        $query = OrganizationLicenseSnapshot::where('organization_id', $organization->id)
            ->orderByDesc('snapshot_month');

        if ($month) {
            $query->where('snapshot_month', $month . '-01');
        }

        $latest = (clone $query)->first();
        $history = (clone $query)->limit(12)->get();

        return response()->json([
            'current' => $latest,
            'price_per_active_user' => 15.00,
            'currency' => 'KES',
            'organization_status' => $organization->status,
            'is_active' => $organization->status === 'active',
            'history' => $history,
        ]);
    }

    public function update(Request $request)
    {
        $organization = $request->user()->organization;

        $isTemplateOnlyUpdate = $this->isTemplateOnlyUpdate($request);
        if (!$request->user()->can('system-settings') && !($isTemplateOnlyUpdate && $request->user()->can('manage-templates'))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        
        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'acronym' => 'sometimes|required|string|max:5|unique:organizations,acronym,' . $organization->id,
            'subscription_tier' => 'sometimes|in:lite,pro,enterprise',
            'status' => 'sometimes|in:active,suspended',
            'client_type' => 'sometimes|in:PPPoE,Hotspot,DHCP,Both',
            'settings' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Handle settings merge - don't replace, merge with existing
        if ($request->has('settings')) {
            $existingSettings = $organization->settings ?? [];
            $newSettings = $request->input('settings');
            
            // Deep merge: combine existing and new settings
            $mergedSettings = $this->mergeSettingsPreservingOltSecrets($existingSettings, $newSettings);
            
            // Update with merged settings
            $organization->update([
                'name' => $request->input('name', $organization->name),
                'acronym' => $request->input('acronym', $organization->acronym),
                'subscription_tier' => $request->input('subscription_tier', $organization->subscription_tier),
                'status' => $request->input('status', $organization->status),
                'client_type' => $request->input('client_type', $organization->client_type),
                'settings' => $mergedSettings,
            ]);
        } else {
            // Update only non-settings fields if settings not provided
            $organization->update($request->only('name', 'acronym', 'subscription_tier', 'status', 'client_type'));
        }

        return response()->json([
            'message' => 'Organization updated successfully',
            'organization' => $this->organizationPayload($organization),
        ]);
    }

    private function isTemplateOnlyUpdate(Request $request): bool
    {
        $payload = $request->all();

        if (array_diff(array_keys($payload), ['settings'])) {
            return false;
        }

        $settings = $request->input('settings');

        if (!is_array($settings) || array_diff(array_keys($settings), ['notes-template'])) {
            return false;
        }

        return is_array($settings['notes-template'] ?? null);
    }

    public function show($id)
    {
        $organization = Organization::withCount([
                'sites',
                'customers',
                'customers as active_customer_count' => function ($query) {
                    $query->where('status', 'Active');
                },
            ])
            ->with(['latestLicenseSnapshot'])
            ->find($id);
        if (!$organization) {
            return response()->json(['message' => 'Organization not found'], 404);
        }
        return response()->json($this->organizationPayload($organization));
    }

    public function licenseBillingById($id)
    {
        $organization = Organization::find($id);
        if (!$organization) {
            return response()->json(['message' => 'Organization not found'], 404);
        }

        $query = OrganizationLicenseSnapshot::where('organization_id', $organization->id)
            ->orderByDesc('snapshot_month');

        $latest = (clone $query)->first();
        $history = (clone $query)->limit(24)->get();

        return response()->json([
            'organization_id' => $organization->id,
            'organization_name' => $organization->name,
            'organization_status' => $organization->status,
            'current' => $latest,
            'price_per_active_user' => 15.00,
            'currency' => 'KES',
            'history' => $history,
        ]);
    }

    public function updateLicenseBillingStatusById(Request $request, $id, $snapshotId)
    {
        $organization = Organization::find($id);
        if (!$organization) {
            return response()->json(['message' => 'Organization not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:billed,paid',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $snapshot = OrganizationLicenseSnapshot::where('organization_id', $organization->id)
            ->where('id', $snapshotId)
            ->first();

        if (!$snapshot) {
            return response()->json(['message' => 'Billing snapshot not found'], 404);
        }

        $status = $request->input('status');
        $snapshot->status = $status;

        if ($status === 'paid') {
            if (!$snapshot->paid_at) {
                $snapshot->paid_at = Carbon::now();
            }
        } else {
            $snapshot->paid_at = null;
        }

        $snapshot->save();

        // If the latest 3 snapshots are paid, automatically reactivate the organization.
        $latestThreeStatuses = OrganizationLicenseSnapshot::where('organization_id', $organization->id)
            ->orderByDesc('snapshot_month')
            ->limit(3)
            ->pluck('status');

        if ($latestThreeStatuses->count() > 0 && $latestThreeStatuses->every(fn ($itemStatus) => $itemStatus === 'paid')) {
            $organization->status = 'active';
            $organization->save();

            DB::connection('radius')->table('nas')
                ->where('organization_id', $organization->id)
                ->update(['status' => 'active']);
        }

        return response()->json([
            'message' => 'Billing status updated successfully',
            'snapshot' => $snapshot,
        ]);
    }

    public function updateById(Request $request, $id)
    {
        $organization = Organization::find($id);
        if (!$organization) {
            return response()->json(['message' => 'Organization not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'acronym' => 'sometimes|required|string|max:5|unique:organizations,acronym,' . $organization->id,
            'subscription_tier' => 'sometimes|in:lite,pro,enterprise',
            'status' => 'sometimes|in:active,suspended',
            'client_type' => 'sometimes|in:PPPoE,Hotspot,DHCP,Both',
            'settings' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        if ($request->has('settings')) {
            $existingSettings = $organization->settings ?? [];
            $newSettings = $request->input('settings');
            $mergedSettings = $this->mergeSettingsPreservingOltSecrets($existingSettings, $newSettings);

            $organization->update([
                'name' => $request->input('name', $organization->name),
                'acronym' => $request->input('acronym', $organization->acronym),
                'subscription_tier' => $request->input('subscription_tier', $organization->subscription_tier),
                'status' => $request->input('status', $organization->status),
                'client_type' => $request->input('client_type', $organization->client_type),
                'settings' => $mergedSettings,
            ]);
        } else {
            $organization->update($request->only('name', 'acronym', 'subscription_tier', 'status', 'client_type'));
        }

        return response()->json([
            'message' => 'Organization updated successfully',
            'organization' => $this->organizationPayload($organization),
        ]);
    }

    public function destroy($id)
    {
        $organization = Organization::find($id);
        if (!$organization) {
            return response()->json(['message' => 'Organization not found'], 404);
        }

        $organization->delete();

        return response()->json(['message' => 'Organization deleted successfully']);
    }

    public function uploadLogo(Request $request)
    {
        if (!$request->user()->can('system-settings')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $validator = Validator::make($request->all(), [
            'logo' => 'required|image|mimes:jpeg,png,gif,webp|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $file = $request->file('logo');
            $filename = 'logo_' . time() . '.' . $file->getClientOriginalExtension();
            $path = $file->storePublicly('logos', 'public');

            $url = asset('storage/' . $path);

            return response()->json([
                'message' => 'Logo uploaded successfully',
                'url' => $url,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to upload logo: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function mergeSettingsPreservingOltSecrets(array $existingSettings, array $newSettings): array
    {
        $existingOltSettings = $existingSettings['olt-gateway'] ?? [];
        $newOltSettings = $newSettings['olt-gateway'] ?? null;

        if (is_array($newOltSettings)) {
            foreach (['olt_password', 'smartolt_api_token', 'smartolt_webhook_secret'] as $secretKey) {
                if (
                    ! array_key_exists($secretKey, $newOltSettings)
                    || $newOltSettings[$secretKey] === null
                    || $newOltSettings[$secretKey] === ''
                ) {
                    unset($newOltSettings[$secretKey]);
                }
            }

            $newSettings['olt-gateway'] = array_merge(
                is_array($existingOltSettings) ? $existingOltSettings : [],
                $newOltSettings
            );
        }

        return array_merge($existingSettings, $newSettings);
    }

    private function organizationPayload(Organization $organization): array
    {
        $payload = $organization->toArray();
        $oltSettings = data_get($payload, 'settings.olt-gateway');

        if (is_array($oltSettings)) {
            foreach ([
                'olt_password' => 'olt_password_configured',
                'smartolt_api_token' => 'smartolt_api_token_configured',
                'smartolt_webhook_secret' => 'smartolt_webhook_secret_configured',
            ] as $secretKey => $statusKey) {
                $oltSettings[$statusKey] = ! empty($oltSettings[$secretKey]);
                unset($oltSettings[$secretKey]);
            }

            $payload['settings']['olt-gateway'] = $oltSettings;
        }

        return $payload;
    }
}