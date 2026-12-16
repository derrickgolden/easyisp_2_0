<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Package;
use App\Models\Payment;
use Illuminate\Http\Request;

class ReportsController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:view-reports');
    }

    public function financialSummary(Request $request)
    {
        $validated = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
        $organizationId = $request->user()->organization_id;

        $paymentTotals = Payment::query()
            ->where('organization_id', $organizationId)
            ->whereDate('created_at', '>=', $validated['start_date'])
            ->whereDate('created_at', '<=', $validated['end_date'])
            ->selectRaw('COALESCE(SUM(amount), 0) as total, COUNT(*) as count')
            ->first();

        $expenseCategories = Expense::query()
            ->where('organization_id', $organizationId)
            ->whereDate('date', '>=', $validated['start_date'])
            ->whereDate('date', '<=', $validated['end_date'])
            ->selectRaw('category, COALESCE(SUM(amount), 0) as total, COUNT(*) as count')
            ->groupBy('category')
            ->orderBy('category')
            ->get();

        $customersWithBalances = Customer::query()
            ->where('organization_id', $organizationId)
            ->where('balance', '!=', 0)
            ->get(['id', 'first_name', 'last_name', 'phone', 'package_id', 'status', 'balance']);
        $arrearsCustomers = $customersWithBalances->filter(fn ($customer) => $customer->balance < 0)->values();
        $surplusCustomers = $customersWithBalances->filter(fn ($customer) => $customer->balance > 0)->values();

        $customerCountsByPackage = Customer::query()
            ->where('organization_id', $organizationId)
            ->selectRaw('package_id, COUNT(*) as customer_count')
            ->groupBy('package_id')
            ->pluck('customer_count', 'package_id');

        $revenueByPackage = Payment::query()
            ->join('customers', function ($join) use ($organizationId) {
                $join->on('payments.customer_id', '=', 'customers.id')
                    ->where('customers.organization_id', '=', $organizationId);
            })
            ->where('payments.organization_id', $organizationId)
            ->whereDate('payments.created_at', '>=', $validated['start_date'])
            ->whereDate('payments.created_at', '<=', $validated['end_date'])
            ->selectRaw('customers.package_id, COALESCE(SUM(payments.amount), 0) as revenue')
            ->groupBy('customers.package_id')
            ->pluck('revenue', 'customers.package_id');

        $totalCustomers = Customer::query()
            ->where('organization_id', $organizationId)
            ->count();

        $packages = Package::query()
            ->where('organization_id', $organizationId)
            ->get(['id', 'name'])
            ->map(function ($package) use ($customerCountsByPackage, $revenueByPackage, $totalCustomers) {
                $customerCount = (int) ($customerCountsByPackage[$package->id] ?? 0);

                return [
                    'id' => (string) $package->id,
                    'name' => $package->name,
                    'count' => $customerCount,
                    'percentage' => $totalCustomers > 0 ? ($customerCount / $totalCustomers) * 100 : 0,
                    'revenue' => (float) ($revenueByPackage[$package->id] ?? 0),
                ];
            })
            ->sortByDesc('revenue')
            ->values();

        $today = now();
        $sevenDaysAgo = $today->copy()->subDays(7);
        $expectedEarnings = Customer::query()
            ->leftJoin('packages', function ($join) use ($organizationId) {
                $join->on('customers.package_id', '=', 'packages.id')
                    ->where('packages.organization_id', '=', $organizationId)
                    ->where('packages.status', '=', 'pppoe');
            })
            ->where('customers.organization_id', $organizationId)
            ->where(function ($query) use ($today, $sevenDaysAgo) {
                $query->where('customers.status', '!=', 'active')
                    ->orWhere(function ($expiredQuery) use ($today, $sevenDaysAgo) {
                        $expiredQuery->where('customers.expiry_date', '<', $today)
                            ->where('customers.expiry_date', '>=', $sevenDaysAgo);
                    });
            })
            ->sum('packages.price');

        $mapCustomer = fn ($customer) => [
            'id' => (string) $customer->id,
            'firstName' => $customer->first_name,
            'lastName' => $customer->last_name,
            'phone' => $customer->phone,
            'packageId' => (string) $customer->package_id,
            'status' => $customer->status,
            'balance' => (float) $customer->balance,
        ];

        return response()->json([
            'revenue' => [
                'total' => (float) ($paymentTotals->total ?? 0),
                'count' => (int) ($paymentTotals->count ?? 0),
            ],
            'expenses' => [
                'total' => (float) $expenseCategories->sum('total'),
                'count' => (int) $expenseCategories->sum('count'),
                'by_category' => $expenseCategories->map(fn ($category) => [
                    'category' => $category->category,
                    'total' => (float) $category->total,
                    'count' => (int) $category->count,
                ])->values(),
            ],
            'expected_earnings' => (float) $expectedEarnings,
            'balances' => [
                'arrears' => [
                    'total' => (float) $arrearsCustomers->sum(fn ($customer) => abs((float) $customer->balance)),
                    'count' => $arrearsCustomers->count(),
                    'customers' => $arrearsCustomers->map($mapCustomer)->values(),
                ],
                'surplus' => [
                    'total' => (float) $surplusCustomers->sum('balance'),
                    'count' => $surplusCustomers->count(),
                    'customers' => $surplusCustomers->map($mapCustomer)->values(),
                ],
            ],
            'packages' => $packages,
        ]);
    }
}
