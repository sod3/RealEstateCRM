<?php

namespace App\Repositories;

use App\Enums\ExpenseStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LeaseStatus;
use App\Enums\MaintenanceStatus;
use App\Enums\PaymentStatus;
use App\Enums\PropertyRentalMode;
use App\Enums\UnitStatus;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Laravel\Connection;

final class MongoOverviewRepository
{
    public function load(Connection $database, User $user, CarbonInterface $now): array
    {
        $properties = $database->table('properties')
            ->whereNull('deleted_at')
            ->when(! $user->isOwner(), fn ($query) => $query->whereIn('id', $database->table('property_user')
                ->where('user_id', $user->id)->pluck('property_id')))
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'rental_mode']);
        $propertyIds = $properties->pluck('id');

        $leases = $database->table('leases')
            ->whereIn('property_id', $propertyIds)
            ->whereNull('deleted_at')
            ->get(['id', 'property_id', 'unit_id', 'status', 'rent_amount', 'currency', 'end_date']);
        $activeLeases = $leases->where('status', LeaseStatus::Active->value);

        $invoices = $database->table('invoices')->whereIn('lease_id', $leases->pluck('id'))
            ->get(['id', 'status', 'currency', 'total', 'amount_paid', 'due_date', 'period_start']);
        $payable = $invoices->whereIn('status', [InvoiceStatus::Pending->value, InvoiceStatus::Partial->value]);
        $today = $now->toDateString();
        $dueSoon = $now->copy()->addDays(30)->toDateString();

        $units = $this->inventory($database, $propertyIds, $activeLeases);
        $wholePropertyLeases = $activeLeases->whereNull('unit_id')->keyBy('property_id');
        $unitsByProperty = $units->groupBy('property_id');
        $statistics = $properties->map(function (object $property) use ($unitsByProperty, $wholePropertyLeases): object {
            $inventory = $unitsByProperty->get($property->id, collect());
            $occupied = $inventory->filter(fn (object $unit): bool => $unit->status === UnitStatus::Occupied->value
                || $unit->active_lease_count > 0
                || $wholePropertyLeases->has($property->id));
            $vacant = $inventory->diffKeys($occupied);

            return (object) [
                'id' => $property->id,
                'name' => $property->name,
                'slug' => $property->slug,
                'units_count' => $inventory->count(),
                'occupied_units_count' => $occupied->count(),
                'maintenance_units_count' => $vacant->where('status', UnitStatus::Maintenance->value)->count(),
                'unavailable_units_count' => $vacant->where('status', UnitStatus::Unavailable->value)->count(),
            ];
        });

        $activity = $this->activity($database, $user);
        $transferable = $properties->where('rental_mode', '!=', PropertyRentalMode::WholeProperty->value)->pluck('id');

        return [
            'statistics' => $statistics,
            'overdue_invoices' => $payable->filter(fn (object $invoice): bool => $this->date($invoice->due_date) < $today),
            'due_today' => $payable->filter(fn (object $invoice): bool => $this->date($invoice->due_date) === $today)->count(),
            'open_maintenance' => $database->table('maintenance_tickets')->whereIn('property_id', $propertyIds)
                ->whereIn('status', [MaintenanceStatus::Reported->value, MaintenanceStatus::InProgress->value])->count(),
            'leases_ending_soon' => $activeLeases->filter(function (object $lease) use ($today, $dueSoon): bool {
                $end = isset($lease->end_date) ? $this->date($lease->end_date) : null;

                return $end !== null && $end > $today && $end <= $dueSoon;
            })->count(),
            'pending_payment_verification' => $database->table('payments')->whereIn('invoice_id', $invoices->pluck('id'))
                ->where('status', PaymentStatus::Pending->value)->count(),
            'finance' => $this->finance($database, $activeLeases, $invoices, $propertyIds, $now),
            ...$activity,
            'forms' => [
                'properties' => $properties->map(fn (object $property): array => ['id' => $property->id, 'name' => $property->name]),
                'units' => $units,
                'transferUnits' => $units->whereIn('property_id', $transferable)->values(),
                'regions' => $database->table('regions')->where('country_code', Setting::get('country_code', 'ID'))
                    ->orderBy('name')->get(['id', 'name']),
                'propertyTypes' => $database->table('property_types')->where('is_active', true)
                    ->orderBy('sort_order')->orderBy('label')->get(['slug', 'label', 'default_rental_mode']),
            ],
        ];
    }

    private function inventory(Connection $database, Collection $propertyIds, Collection $activeLeases): Collection
    {
        $units = $database->table('units')->whereIn('property_id', $propertyIds)
            ->whereNull('deleted_at')->orderBy('name')->get(['id', 'slug', 'name', 'property_id', 'status']);
        $leasesByUnit = $activeLeases->whereNotNull('unit_id')->groupBy('unit_id');
        $tenancies = $database->table('lease_tenant')->whereIn('lease_id', $activeLeases->pluck('id'))->get();
        $tenants = $database->table('tenants')->whereIn('id', $tenancies->pluck('tenant_id'))
            ->whereNull('deleted_at')->get(['id', 'name'])->keyBy('id');
        $tenanciesByLease = $tenancies->groupBy('lease_id');
        $transfers = $database->table('lease_unit_histories')->whereIn('from_unit_id', $units->pluck('id'))
            ->where('reason', 'maintenance')->pluck('from_unit_id')->flip();

        return $units->map(function (object $unit) use ($leasesByUnit, $tenanciesByLease, $tenants, $transfers): object {
            $leases = $leasesByUnit->get($unit->id, collect());
            $unit->active_lease_count = $leases->count();
            $unit->has_maintenance_transfer = $transfers->has($unit->id) ? 1 : null;
            $unit->leases = $leases->map(function (object $lease) use ($tenanciesByLease, $tenants): object {
                $lease->tenants = $tenanciesByLease->get($lease->id, collect())->map(function (object $membership) use ($tenants): ?object {
                    $tenant = $tenants->get($membership->tenant_id);

                    return $tenant ? (object) [...(array) $tenant, 'pivot' => $membership] : null;
                })->filter()->values();

                return $lease;
            });

            return $unit;
        });
    }

    private function finance(Connection $database, Collection $activeLeases, Collection $invoices, Collection $propertyIds, CarbonInterface $now): array
    {
        $monthStart = $now->copy()->startOfMonth()->toDateString();
        $monthEnd = $now->copy()->endOfMonth()->toDateString();
        $monthInvoices = $invoices->filter(function (object $invoice) use ($monthStart, $monthEnd): bool {
            $period = $this->date($invoice->period_start);

            return $period >= $monthStart && $period <= $monthEnd;
        });
        $expenseStart = $now->copy()->startOfMonth()->subMonthNoOverflow();

        return [
            'active_leases' => $activeLeases,
            'payments' => $database->table('payments')->whereIn('invoice_id', $monthInvoices->pluck('id'))
                ->where('status', PaymentStatus::Confirmed->value)->get(['currency', 'amount']),
            'invoices' => $monthInvoices->whereIn('status', [InvoiceStatus::Pending->value, InvoiceStatus::Partial->value]),
            'expenses' => $database->table('expenses')->whereIn('property_id', $propertyIds)
                ->where('status', ExpenseStatus::Active->value)
                ->whereDate('expense_date', '>=', $expenseStart)
                ->whereDate('expense_date', '<=', $now->copy()->endOfMonth())
                ->get(['expense_date', 'amount', 'currency'])
                ->map(fn (object $expense): object => (object) [...(array) $expense, 'expense_date' => $this->date($expense->expense_date)]),
        ];
    }

    private function activity(Connection $database, User $user): array
    {
        $rows = $database->table('audit_logs')->when(! $user->isOwner(), fn ($query) => $query
            ->where('actor_type', $user->getMorphClass())->where('actor_id', $user->id))
            ->latest()->limit(10)->get();
        $actors = $database->table('users')->whereIn('id', $rows->pluck('actor_id')->filter()->unique())
            ->get(['id', 'name'])->keyBy('id');
        $subjects = $rows->groupBy(fn (object $row): string => class_basename($row->auditable_type ?? ''));
        $payments = $database->table('payments')->whereIn('id', $subjects->get('Payment', collect())->pluck('auditable_id'))
            ->get(['id', 'invoice_id']);
        $invoiceIds = $subjects->get('Invoice', collect())->pluck('auditable_id')->merge($payments->pluck('invoice_id'))->unique();
        $invoices = $database->table('invoices')->whereIn('id', $invoiceIds)->get(['id', 'lease_id'])->keyBy('id');

        return [
            'logs' => $rows->map(function (object $row) use ($actors, $user): AuditLog {
                $attributes = (array) $row;
                if (($row->created_at ?? null) instanceof UTCDateTime) {
                    $attributes['created_at'] = $row->created_at->toDateTimeImmutable();
                }

                $log = (new AuditLog)->newFromBuilder($attributes);
                $log->setRelation('actor', ($row->actor_type ?? null) === $user->getMorphClass()
                    ? $actors->get($row->actor_id)
                    : null);

                return $log;
            }),
            'payments' => $payments->map(fn (object $payment): object => (object) [
                ...((array) $payment),
                'invoice' => $invoices->get($payment->invoice_id),
            ])->keyBy('id'),
            'invoices' => $invoices,
        ];
    }

    private function date(mixed $value): string
    {
        return CarbonImmutable::parse($value instanceof UTCDateTime ? $value->toDateTimeImmutable() : $value)->toDateString();
    }
}
