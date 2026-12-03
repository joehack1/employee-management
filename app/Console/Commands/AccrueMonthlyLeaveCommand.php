<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveTransaction;
use App\Models\LeaveType;
use App\Services\LeaveLedgerService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AccrueMonthlyLeaveCommand extends Command
{
    protected $signature = 'leave:accrue-monthly {--date= : Accrual date for an administrative run (YYYY-MM-DD)}';

    protected $description = 'Accrue monthly annual leave based on employee tenure';

    public function handle(): int
    {
        $date = $this->option('date')
            ? Carbon::parse($this->option('date'))->startOfDay()
            : Carbon::today();
        $periodDate = $date->copy()->startOfMonth();
        $period = $periodDate->format('Y-m');
        $leaveType = LeaveType::where('code', 'annual')->first();

        if (!$leaveType) {
            $this->warn('Annual leave type was not found. No balances were changed.');
            return self::SUCCESS;
        }

        $credited = 0;
        Employee::query()
            ->where('employment_status', 'active')
            ->whereDate('date_employed', '<=', $periodDate->toDateString())
            ->orderBy('id')
            ->chunkById(100, function ($employees) use ($periodDate, $period, $leaveType, &$credited) {
                foreach ($employees as $employee) {
                    if ($periodDate->month === 1) {
                        app(LeaveLedgerService::class)->applyCarryForward(
                            $employee,
                            $leaveType,
                            $periodDate->year - 1,
                            $periodDate->year
                        );
                    }

                    $reason = "Monthly annual leave earned {$period}";
                    $monthlyAccrual = $employee->annualLeaveAccrualAllowance($periodDate) / 12;

                    DB::transaction(function () use ($employee, $periodDate, $leaveType, $reason, $monthlyAccrual, &$credited) {
                        // Serialize the idempotency check and credit per employee, including
                        // when the scheduled command and HR's manual run overlap.
                        Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
                        $alreadyCredited = LeaveTransaction::where('employee_id', $employee->id)
                            ->where('leave_type_id', $leaveType->id)
                            ->where('type', 'accrual')
                            ->where('reason', $reason)
                            ->exists();

                        if ($alreadyCredited) {
                            return;
                        }

                        $balance = LeaveBalance::firstOrCreate(
                            ['employee_id' => $employee->id, 'leave_type_id' => $leaveType->id, 'year' => $periodDate->year],
                            ['entitled_days' => 0, 'carried_forward_days' => 0, 'manual_adjustment_days' => 0, 'used_days' => 0, 'pending_days' => 0]
                        );

                        $balance = LeaveBalance::whereKey($balance->id)->lockForUpdate()->first();
                        $employee->annual_entitlement = $monthlyAccrual * 12;
                        $employee->save();
                        $balance->entitled_days = (float) $balance->entitled_days + $monthlyAccrual;
                        $balance->save();

                        LeaveTransaction::create([
                            'employee_id' => $employee->id,
                            'leave_type_id' => $leaveType->id,
                            'type' => 'accrual',
                            'amount' => $monthlyAccrual,
                            'running_balance' => $balance->available_days,
                            'reason' => $reason,
                            'created_by' => null,
                        ]);

                        $credited++;
                    });
                }
            });

        $this->info("Accrued annual leave for {$credited} employee(s) in {$period}.");
        return self::SUCCESS;
    }
}
