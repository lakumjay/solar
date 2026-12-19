<?php

namespace App\Services;

use App\Models\Company;
use App\Models\ExpenseSettlement;
use App\Models\SharedExpense;
use App\Models\SharedExpenseAllocation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class SharedExpenseService
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function savePercentages(array $rows, User $actor): array
    {
        return DB::transaction(function () use ($rows, $actor) {
            $companies = Company::where('active', true)->orderBy('id')->lockForUpdate()->get();
            $submitted = collect($rows)->keyBy(fn (array $row) => (int) $row['company_id']);

            if ($companies->pluck('id')->sort()->values()->all() !== $submitted->keys()->map(fn ($id) => (int) $id)->sort()->values()->all()) {
                throw ValidationException::withMessages(['percentages' => 'Submit one percentage for every active company.']);
            }

            $totalBasisPoints = $submitted->sum(fn (array $row) => $this->percentageBasisPoints($row['percentage']));
            if ($totalBasisPoints !== 10000) {
                throw ValidationException::withMessages(['percentages' => 'Active company percentages must total exactly 100%.']);
            }

            foreach ($companies as $company) {
                $company->update(['expense_percentage' => $this->percentageBasisPoints($submitted[$company->id]['percentage']) / 100]);
            }

            $this->activity->log($actor, null, 'updated', 'expense_percentages', null, 'Shared expense percentages updated', [
                'percentages' => $companies->mapWithKeys(fn (Company $company) => [$company->name => (float) $company->fresh()->expense_percentage])->all(),
            ]);

            return $this->settings();
        });
    }

    /**
     * Recalculate allocations for all active shared expenses according to active company percentages
     */
    public function recalculateAllHistoricalExpenses(): int
    {
        return DB::transaction(function () {
            $companies = Company::where('active', true)->orderBy('id')->get();
            if ($companies->isEmpty()) {
                return 0;
            }

            $percentages = $companies->map(fn (Company $company) => [
                'company_id' => $company->id,
                'percentage' => (float) $company->expense_percentage,
            ]);

            $expenses = SharedExpense::where('status', 'active')
                ->where('entry_type', 'expense')
                ->get();

            $count = 0;
            foreach ($expenses as $expense) {
                $this->replaceAllocations($expense, (float) $expense->amount, $percentages);
                $count++;
            }

            // Also update any active reversals based on their original expense
            $reversals = SharedExpense::with('allocations')
                ->where('status', 'active')
                ->where('entry_type', 'reversal')
                ->whereNotNull('reverses_expense_id')
                ->get();

            foreach ($reversals as $reversal) {
                $original = SharedExpense::with('allocations')->find($reversal->reverses_expense_id);
                if ($original) {
                    $reversal->allocations()->delete();
                    foreach ($original->allocations as $origAlloc) {
                        SharedExpenseAllocation::create([
                            'shared_expense_id' => $reversal->id,
                            'company_id' => $origAlloc->company_id,
                            'percentage' => $origAlloc->percentage,
                            'share_amount' => -1 * (float) $origAlloc->share_amount,
                        ]);
                    }
                }
            }

            return $count;
        });
    }

    public function settings(): array
    {
        $companies = Company::where('active', true)->orderBy('name')->get(['id', 'name', 'expense_percentage']);
        $total = round($companies->sum(fn (Company $company) => (float) $company->expense_percentage), 2);

        return [
            'companies' => $companies->map(fn (Company $company) => [
                'id' => $company->id,
                'name' => $company->name,
                'percentage' => (float) $company->expense_percentage,
            ])->all(),
            'total' => $total,
            'configured' => abs($total - 100) < 0.001,
        ];
    }

    public function createExpense(array $data, ?UploadedFile $receipt, User $actor): SharedExpense
    {
        $receiptPath = $receipt?->store('expense-receipts', 'local');

        try {
            return DB::transaction(function () use ($data, $receiptPath, $actor) {
                $companies = Company::where('active', true)->orderBy('id')->lockForUpdate()->get();
                $this->assertConfigured($companies);
                abort_unless($companies->contains('id', (int) $data['payer_company_id']), 422, 'Paying company must be active.');

                $scope = $data['allocation_scope'] ?? 'all';
                $expense = SharedExpense::create([
                    ...collect($data)->only(['expense_date', 'payer_company_id', 'purchaser_name', 'description', 'amount', 'notes'])->all(),
                    'allocation_scope' => $scope,
                    'receipt_path' => $receiptPath,
                    'entry_type' => 'expense',
                    'status' => 'active',
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
                $percentages = $this->resolveExpensePercentages($data, $companies);
                $this->replaceAllocations($expense, (float) $data['amount'], $percentages, $data['payers'] ?? []);
                $this->activity->log($actor, $expense->payer_company_id, 'created', 'shared_expense', $expense->id, "Shared expense {$expense->description} created", ['amount' => (float) $expense->amount]);

                return $expense->load(['payerCompany:id,name', 'allocations.company:id,name', 'creator:id,name']);
            });
        } catch (Throwable $error) {
            if ($receiptPath) {
                Storage::disk('local')->delete($receiptPath);
            }
            throw $error;
        }
    }

    public function updateExpense(SharedExpense $expense, array $data, ?UploadedFile $receipt, User $actor): SharedExpense
    {
        $newReceiptPath = $receipt?->store('expense-receipts', 'local');
        $oldReceiptPath = $expense->receipt_path;

        try {
            $updated = DB::transaction(function () use ($expense, $data, $newReceiptPath, $actor) {
                $expense = SharedExpense::with('allocations')->lockForUpdate()->findOrFail($expense->id);
                $this->assertEditable($expense);
                abort_unless(Company::whereKey($data['payer_company_id'])->where('active', true)->exists(), 422, 'Paying company must be active.');

                $scope = $data['allocation_scope'] ?? $expense->allocation_scope ?? 'all';
                $expense->fill(collect($data)->only(['expense_date', 'payer_company_id', 'purchaser_name', 'description', 'amount', 'notes'])->all());
                $expense->allocation_scope = $scope;
                if ($newReceiptPath) {
                    $expense->receipt_path = $newReceiptPath;
                } elseif (! empty($data['remove_receipt'])) {
                    $expense->receipt_path = null;
                }
                $expense->updated_by = $actor->id;
                $expense->save();

                $companies = Company::where('active', true)->orderBy('id')->get();
                $percentages = ! empty($data['beneficiary_company_ids']) || ! empty($data['allocation_scope'])
                    ? $this->resolveExpensePercentages($data, $companies)
                    : $expense->allocations->map(fn (SharedExpenseAllocation $allocation) => [
                        'company_id' => $allocation->company_id,
                        'percentage' => (float) $allocation->percentage,
                    ]);
                $this->replaceAllocations($expense, (float) $expense->amount, $percentages, $data['payers'] ?? []);
                $this->activity->log($actor, $expense->payer_company_id, 'updated', 'shared_expense', $expense->id, "Shared expense {$expense->description} updated", ['amount' => (float) $expense->amount]);

                return $expense->fresh()->load(['payerCompany:id,name', 'allocations.company:id,name', 'creator:id,name']);
            });
        } catch (Throwable $error) {
            if ($newReceiptPath) {
                Storage::disk('local')->delete($newReceiptPath);
            }
            throw $error;
        }

        if (($newReceiptPath || ! empty($data['remove_receipt'])) && $oldReceiptPath && $oldReceiptPath !== $updated->receipt_path) {
            Storage::disk('local')->delete($oldReceiptPath);
        }

        return $updated;
    }

    public function cancelExpense(SharedExpense $expense, User $actor): SharedExpense
    {
        return DB::transaction(function () use ($expense, $actor) {
            $expense = SharedExpense::lockForUpdate()->findOrFail($expense->id);
            $this->assertEditable($expense);
            $expense->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'updated_by' => $actor->id]);
            $this->activity->log($actor, $expense->payer_company_id, 'cancelled', 'shared_expense', $expense->id, "Shared expense {$expense->description} cancelled");

            return $expense;
        });
    }

    public function reverseExpense(SharedExpense $expense, User $actor): SharedExpense
    {
        return DB::transaction(function () use ($expense, $actor) {
            $expense = SharedExpense::with('allocations')->lockForUpdate()->findOrFail($expense->id);
            abort_unless($expense->entry_type === 'expense' && $expense->status === 'active' && $expense->locked_at, 422, 'Only an active locked expense can be reversed.');

            $reversal = SharedExpense::create([
                'expense_date' => today(),
                'payer_company_id' => $expense->payer_company_id,
                'purchaser_name' => $expense->purchaser_name,
                'description' => 'Reversal: '.$expense->description,
                'amount' => -1 * (float) $expense->amount,
                'notes' => 'Reverses expense #'.$expense->id,
                'entry_type' => 'reversal',
                'status' => 'active',
                'reverses_expense_id' => $expense->id,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            foreach ($expense->allocations as $allocation) {
                SharedExpenseAllocation::create([
                    'shared_expense_id' => $reversal->id,
                    'company_id' => $allocation->company_id,
                    'percentage' => $allocation->percentage,
                    'share_amount' => -1 * (float) $allocation->share_amount,
                ]);
            }
            $expense->update(['status' => 'reversed', 'updated_by' => $actor->id]);
            $this->activity->log($actor, $expense->payer_company_id, 'reversed', 'shared_expense', $expense->id, "Shared expense {$expense->description} reversed", ['reversal_id' => $reversal->id]);

            return $reversal->load(['payerCompany:id,name', 'allocations.company:id,name', 'creator:id,name']);
        });
    }

    public function createSettlement(array $data, User $actor): ExpenseSettlement
    {
        return DB::transaction(function () use ($data, $actor) {
            $companyIds = [(int) $data['from_company_id'], (int) $data['to_company_id']];
            Company::whereIn('id', $companyIds)->orderBy('id')->lockForUpdate()->get();
            $balance = $this->pairBalanceAsOf($companyIds[0], $companyIds[1], Carbon::parse($data['settled_on']));

            if (! $balance || $balance['status'] === 'cleared') {
                throw ValidationException::withMessages(['amount' => 'These companies do not have an open balance.']);
            }
            if ($balance['debtor_company_id'] !== $companyIds[0] || $balance['creditor_company_id'] !== $companyIds[1]) {
                throw ValidationException::withMessages(['from_company_id' => 'Settlement direction must follow the current debtor and creditor.']);
            }
            if ($this->moneyCents($data['amount']) > $this->moneyCents($balance['amount'])) {
                throw ValidationException::withMessages(['amount' => 'Settlement cannot exceed the open balance.']);
            }

            $settlement = ExpenseSettlement::create([
                ...collect($data)->only(['settled_on', 'from_company_id', 'to_company_id', 'amount', 'notes'])->all(),
                'created_by' => $actor->id,
            ]);
            $this->lockAffectedExpenses($settlement);
            $this->activity->log($actor, $settlement->from_company_id, 'created', 'expense_settlement', $settlement->id, 'Shared expense balance settled', [
                'from_company_id' => $settlement->from_company_id,
                'to_company_id' => $settlement->to_company_id,
                'amount' => (float) $settlement->amount,
            ]);

            return $settlement->load(['fromCompany:id,name', 'toCompany:id,name', 'creator:id,name']);
        });
    }

    public function dashboard(User $user, Carbon $from, Carbon $to, ?int $selectedCompanyId = null): array
    {
        $allExpenses = SharedExpense::with(['payerCompany:id,name', 'allocations.company:id,name', 'creator:id,name'])
            ->whereDate('expense_date', '<=', today())
            ->orderBy('expense_date')
            ->orderBy('id')
            ->get();
        $expenses = $allExpenses->where('status', '!=', 'cancelled')->values();
        $settlements = ExpenseSettlement::with(['fromCompany:id,name', 'toCompany:id,name', 'creator:id,name'])
            ->whereDate('settled_on', '<=', today())
            ->orderBy('settled_on')
            ->orderBy('id')
            ->get();
        $allPairs = collect($this->pairBalances($expenses, $settlements));
        $pairs = $allPairs;
        $companyId = $user->role === 'super_admin' ? ($selectedCompanyId ?: null) : (int) $user->company_id;
        if ($companyId) {
            $pairs = $pairs->filter(fn (array $pair) => in_array($companyId, $pair['company_ids'], true))->values();
        }

        $settlementStatuses = $this->settlementStatuses($expenses, $settlements);
        // Ledger shows the current hisaab only. Once a full settlement
        // clears every balance, older entries move to history (never
        // deleted) and the date filter starts from the new hisaab.
        $split = $this->periodSplit($allExpenses, $settlements);
        $companyVisible = fn (SharedExpense $expense) => ! $companyId || $expense->payer_company_id === $companyId || $expense->allocations->contains(fn ($allocation) => $allocation->company_id === $companyId && (abs((float) $allocation->share_amount) > 0.0001 || (float) ($allocation->amount_paid ?? 0) > 0.0001));
        $visibleExpenses = $allExpenses->whereIn('id', $split['current_expense_ids'])
            ->filter(fn (SharedExpense $expense) => $expense->expense_date->betweenIncluded($from, $to))
            ->filter($companyVisible);
        $visibleSettlements = $settlements->whereIn('id', $split['current_settlement_ids'])
            ->filter(fn (ExpenseSettlement $settlement) => $settlement->settled_on->betweenIncluded($from, $to))
            ->filter(fn (ExpenseSettlement $settlement) => ! $companyId || in_array($companyId, [$settlement->from_company_id, $settlement->to_company_id], true));
        $entries = $visibleExpenses->map(fn (SharedExpense $expense) => $this->expensePayload($expense, $user))
            ->concat($visibleSettlements->map(fn (ExpenseSettlement $settlement) => $this->settlementPayload($settlement, $settlementStatuses[$settlement->id] ?? 'partial')))
            ->sortByDesc(fn (array $entry) => $entry['date'].' '.str_pad((string) $entry['id'], 12, '0', STR_PAD_LEFT))
            ->values();
        $historyEntries = $allExpenses->whereIn('id', $split['history_expense_ids'])->filter($companyVisible)
            ->map(fn (SharedExpense $expense) => $this->expensePayload($expense, $user))
            ->concat($settlements->whereIn('id', $split['history_settlement_ids'])
                ->filter(fn (ExpenseSettlement $settlement) => ! $companyId || in_array($companyId, [$settlement->from_company_id, $settlement->to_company_id], true))
                ->map(fn (ExpenseSettlement $settlement) => $this->settlementPayload($settlement, $settlementStatuses[$settlement->id] ?? 'partial')))
            ->sortByDesc(fn (array $entry) => $entry['date'].' '.str_pad((string) $entry['id'], 12, '0', STR_PAD_LEFT))
            ->values();

        $currentAll = $allExpenses->whereIn('id', $split['current_expense_ids'])->where('status', '!=', 'cancelled');
        $minExpenseDate = $currentAll->min('expense_date')?->toDateString() ?? $split['period_start_date'];
        $maxExpenseDate = $currentAll->max('expense_date')?->toDateString() ?? today()->toDateString();
        if ($maxExpenseDate < $minExpenseDate) {
            $maxExpenseDate = $minExpenseDate;
        }

        $currentExpenses = $this->currentPeriodExpenses($expenses, $settlements);

        return [
            'settings' => $this->settings(),
            'summary' => $this->summary($pairs, $companyId, $entries),
            // Current hisaab only: once every balance is settled the pool
            // restarts from zero and settled expenses live in history only.
            'gujarati_summary' => $this->gujaratiCompanySummary($currentExpenses, $allPairs, $companyId),
            'settlements_history' => $this->settlementsHistory($expenses, $settlements, $companyId),
            'balances' => $pairs->values()->all(),
            'entries' => $entries->all(),
            'history_entries' => $historyEntries->all(),
            'current_period_start' => $minExpenseDate,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'min_date' => $minExpenseDate,
            'max_date' => $maxExpenseDate,
            'selected_company_id' => $companyId,
            'can_manage' => $user->role === 'super_admin',
        ];
    }

    public function canViewReceipt(SharedExpense $expense, User $user): bool
    {
        if ($user->role === 'super_admin') {
            return true;
        }

        return $user->company_id && ($expense->payer_company_id === (int) $user->company_id
            || $expense->allocations()->where('company_id', $user->company_id)->where('share_amount', '!=', 0)->exists());
    }

    private function replaceAllocations(SharedExpense $expense, float $amount, Collection $percentages, array $payers = []): void
    {
        $expense->allocations()->delete();
        $payerMap = collect($payers)->pluck('amount_paid', 'company_id')->all();
        $allocated = $this->allocate($amount, $percentages);

        foreach ($allocated as $row) {
            $companyId = (int) $row['company_id'];
            $amountPaid = 0.0;
            if (! empty($payerMap)) {
                $amountPaid = (float) ($payerMap[$companyId] ?? 0);
            } else {
                $amountPaid = $companyId === (int) $expense->payer_company_id ? $amount : 0.0;
            }

            SharedExpenseAllocation::create([
                'shared_expense_id' => $expense->id,
                'company_id' => $companyId,
                'percentage' => $row['percentage'],
                'share_amount' => $row['share_amount'],
                'amount_paid' => $amountPaid,
            ]);
        }

        // If paying company was not among allocated beneficiaries, create record for its payment
        if (! empty($payerMap)) {
            foreach ($payerMap as $cid => $paid) {
                if ((float) $paid > 0 && ! collect($allocated)->contains('company_id', (int) $cid)) {
                    SharedExpenseAllocation::create([
                        'shared_expense_id' => $expense->id,
                        'company_id' => (int) $cid,
                        'percentage' => 0,
                        'share_amount' => 0,
                        'amount_paid' => (float) $paid,
                    ]);
                }
            }
        } elseif ((int) $expense->payer_company_id && ! collect($allocated)->contains('company_id', (int) $expense->payer_company_id)) {
            SharedExpenseAllocation::create([
                'shared_expense_id' => $expense->id,
                'company_id' => (int) $expense->payer_company_id,
                'percentage' => 0,
                'share_amount' => 0,
                'amount_paid' => $amount,
            ]);
        }
    }

    private function resolveExpensePercentages(array $data, Collection $companies): Collection
    {
        $scope = $data['allocation_scope'] ?? 'all';
        $beneficiaryIds = collect($data['beneficiary_company_ids'] ?? [])->map(fn ($id) => (int) $id)->filter();

        if ($scope === 'single' && $beneficiaryIds->isNotEmpty()) {
            return collect([[
                'company_id' => $beneficiaryIds->first(),
                'percentage' => 100.0,
            ]]);
        }

        if ($scope === 'two' && $beneficiaryIds->count() >= 2) {
            $selected = $companies->whereIn('id', $beneficiaryIds->take(2)->all());
            $sumMaster = (float) $selected->sum('expense_percentage');
            if ($sumMaster > 0) {
                $pct1 = round(((float) $selected->first()->expense_percentage / $sumMaster) * 100, 2);
                $pct2 = round(100 - $pct1, 2);

                return collect([
                    ['company_id' => $selected->first()->id, 'percentage' => $pct1],
                    ['company_id' => $selected->last()->id, 'percentage' => $pct2],
                ]);
            }

            return collect([
                ['company_id' => $selected->first()->id, 'percentage' => 50.0],
                ['company_id' => $selected->last()->id, 'percentage' => 50.0],
            ]);
        }

        return $companies->map(fn (Company $company) => [
            'company_id' => $company->id,
            'percentage' => (float) $company->expense_percentage,
        ]);
    }

    private function allocate(float $amount, Collection $percentages): array
    {
        $rows = $percentages
            ->map(fn (array $row) => [
                'company_id' => (int) $row['company_id'],
                'percentage' => $this->percentageBasisPoints($row['percentage']) / 100,
                'basis_points' => $this->percentageBasisPoints($row['percentage']),
            ])
            ->filter(fn (array $row) => $row['basis_points'] > 0)
            ->values();
        abort_if($rows->isEmpty(), 422, 'At least one company must have an expense percentage.');
        abort_unless($rows->sum('basis_points') === 10000, 422, 'Expense percentages must total exactly 100%.');

        $amountCents = $this->moneyCents($amount);
        $allocated = $rows->map(fn (array $row) => [
            ...$row,
            'share_cents' => (int) round($amountCents * $row['basis_points'] / 10000, 0, PHP_ROUND_HALF_UP),
        ]);
        $residual = $amountCents - $allocated->sum('share_cents');
        $target = $allocated->sortBy(fn (array $row) => [-$row['basis_points'], $row['company_id']])->keys()->first();
        $allocated[$target] = [...$allocated[$target], 'share_cents' => $allocated[$target]['share_cents'] + $residual];

        return $allocated->map(fn (array $row) => [
            'company_id' => $row['company_id'],
            'percentage' => $row['percentage'],
            'share_amount' => $row['share_cents'] / 100,
        ])->all();
    }

    private function pairBalances(Collection $expenses, Collection $settlements): array
    {
        $companies = Company::all(['id', 'name'])->keyBy('id');
        $balances = [];
        foreach ($expenses as $expense) {
            foreach ($expense->allocations as $allocation) {
                if ($allocation->company_id === $expense->payer_company_id || abs((float) $allocation->share_amount) < 0.0001) {
                    continue;
                }
                $this->applyPairAmount($balances, $allocation->company_id, $expense->payer_company_id, $this->moneyCents($allocation->share_amount));
            }
        }
        foreach ($settlements as $settlement) {
            $this->applyPairAmount($balances, $settlement->from_company_id, $settlement->to_company_id, -$this->moneyCents($settlement->amount));
        }

        return collect($balances)->map(function (array $pair) use ($companies) {
            $amount = $pair['cents'];
            $cleared = $amount === 0;
            $debtorId = $cleared ? null : ($amount > 0 ? $pair['first_id'] : $pair['second_id']);
            $creditorId = $cleared ? null : ($amount > 0 ? $pair['second_id'] : $pair['first_id']);

            return [
                'key' => $pair['first_id'].'-'.$pair['second_id'],
                'company_ids' => [$pair['first_id'], $pair['second_id']],
                'first_company' => ['id' => $pair['first_id'], 'name' => $companies[$pair['first_id']]?->name],
                'second_company' => ['id' => $pair['second_id'], 'name' => $companies[$pair['second_id']]?->name],
                'debtor_company_id' => $debtorId,
                'debtor_company' => $debtorId ? ['id' => $debtorId, 'name' => $companies[$debtorId]?->name] : null,
                'creditor_company_id' => $creditorId,
                'creditor_company' => $creditorId ? ['id' => $creditorId, 'name' => $companies[$creditorId]?->name] : null,
                'amount' => abs($amount) / 100,
                'status' => $cleared ? 'cleared' : 'open',
            ];
        })->sortBy(fn (array $pair) => ($pair['first_company']['name'] ?? '').($pair['second_company']['name'] ?? ''))->values()->all();
    }

    private function pairBalanceAsOf(int $firstCompanyId, int $secondCompanyId, Carbon $date): ?array
    {
        $expenses = SharedExpense::with('allocations')
            ->where('status', '!=', 'cancelled')
            ->whereDate('expense_date', '<=', $date)
            ->get();
        $settlements = ExpenseSettlement::whereDate('settled_on', '<=', $date)->get();

        return collect($this->pairBalances($expenses, $settlements))
            ->first(fn (array $pair) => $pair['company_ids'] === collect([$firstCompanyId, $secondCompanyId])->sort()->values()->all());
    }

    /**
     * Expenses belonging to the current, not yet fully settled hisaab.
     *
     * Events are replayed in recorded order. Whenever a settlement brings
     * every company pair balance to zero, that point closes the period:
     * expenses recorded up to it stay in the ledger/history but no longer
     * count in the current pool, paid or expected share. Expenses recorded
     * after it (including backdated ones) start the new hisaab from zero.
     */
    private function currentPeriodExpenses(Collection $expenses, Collection $settlements): Collection
    {
        if ($settlements->isEmpty()) {
            return $expenses->values();
        }

        $events = collect();
        foreach ($expenses as $expense) {
            $events->push([
                'recorded_at' => $expense->created_at?->format('Y-m-d H:i:s.u') ?? $expense->expense_date->toDateString(),
                'type' => 'expense',
                'id' => $expense->id,
                'expense' => $expense,
            ]);
        }
        foreach ($settlements as $settlement) {
            $events->push([
                'recorded_at' => $settlement->created_at?->format('Y-m-d H:i:s.u') ?? $settlement->settled_on->toDateString(),
                'type' => 'settlement',
                'id' => $settlement->id,
                'settlement' => $settlement,
            ]);
        }
        $events = $events->sortBy(fn (array $event) => $event['recorded_at'].' '.($event['type'] === 'expense' ? '0' : '1').' '.str_pad((string) $event['id'], 12, '0', STR_PAD_LEFT))->values();

        $balances = [];
        $periodStartIndex = 0;
        foreach ($events as $index => $event) {
            if ($event['type'] === 'expense') {
                foreach ($event['expense']->allocations as $allocation) {
                    if ($allocation->company_id !== $event['expense']->payer_company_id && abs((float) $allocation->share_amount) > 0.0001) {
                        $this->applyPairAmount($balances, $allocation->company_id, $event['expense']->payer_company_id, $this->moneyCents($allocation->share_amount));
                    }
                }
                continue;
            }

            $settlement = $event['settlement'];
            $this->applyPairAmount($balances, $settlement->from_company_id, $settlement->to_company_id, -$this->moneyCents($settlement->amount));
            $allCleared = collect($balances)->every(fn (array $pair) => $pair['cents'] === 0);
            if ($allCleared) {
                $periodStartIndex = $index + 1;
            }
        }

        return $events->slice($periodStartIndex)
            ->where('type', 'expense')
            ->map(fn (array $event) => $event['expense'])
            ->values();
    }

    /**
     * Split recorded events at the last full settlement (every pair
     * balance zero). Events up to and including it are history; events
     * recorded after it are the current hisaab shown in the ledger.
     */
    private function periodSplit(Collection $allExpenses, Collection $settlements): array
    {
        $events = collect();
        foreach ($allExpenses as $expense) {
            $events->push(['recorded_at' => $expense->created_at?->format('Y-m-d H:i:s.u') ?? $expense->expense_date->toDateString(), 'type' => 'expense', 'id' => $expense->id, 'expense' => $expense]);
        }
        foreach ($settlements as $settlement) {
            $events->push(['recorded_at' => $settlement->created_at?->format('Y-m-d H:i:s.u') ?? $settlement->settled_on->toDateString(), 'type' => 'settlement', 'id' => $settlement->id, 'settlement' => $settlement]);
        }
        $events = $events->sortBy(fn (array $event) => $event['recorded_at'].' '.($event['type'] === 'expense' ? '0' : '1').' '.str_pad((string) $event['id'], 12, '0', STR_PAD_LEFT))->values();

        $balances = [];
        $boundaryIndex = -1;
        $boundaryDate = null;
        foreach ($events as $index => $event) {
            if ($event['type'] === 'expense') {
                if ($event['expense']->status !== 'cancelled') {
                    foreach ($event['expense']->allocations as $allocation) {
                        if ($allocation->company_id !== $event['expense']->payer_company_id && abs((float) $allocation->share_amount) > 0.0001) {
                            $this->applyPairAmount($balances, $allocation->company_id, $event['expense']->payer_company_id, $this->moneyCents($allocation->share_amount));
                        }
                    }
                }
                continue;
            }
            $settlement = $event['settlement'];
            $this->applyPairAmount($balances, $settlement->from_company_id, $settlement->to_company_id, -$this->moneyCents($settlement->amount));
            if (collect($balances)->every(fn (array $pair) => $pair['cents'] === 0)) {
                $boundaryIndex = $index;
                $boundaryDate = $settlement->settled_on->copy()->addDay()->toDateString();
            }
        }

        $history = $events->slice(0, $boundaryIndex + 1);
        $current = $events->slice($boundaryIndex + 1);

        return [
            'history_expense_ids' => $history->where('type', 'expense')->pluck('id')->all(),
            'history_settlement_ids' => $history->where('type', 'settlement')->pluck('id')->all(),
            'current_expense_ids' => $current->where('type', 'expense')->pluck('id')->all(),
            'current_settlement_ids' => $current->where('type', 'settlement')->pluck('id')->all(),
            'period_start_date' => $boundaryDate ?? ($allExpenses->where('status', '!=', 'cancelled')->min('expense_date')?->toDateString() ?? today()->toDateString()),
        ];
    }

    /**
     * Complete settlement record for the Settlement History tab, newest
     * first, with the pair balance that remained after each settlement.
     */
    private function settlementsHistory(Collection $expenses, Collection $settlements, ?int $companyId): array
    {
        $statuses = $this->settlementStatuses($expenses, $settlements);
        $remaining = $this->settlementRemainingBalances($expenses, $settlements);

        return $settlements
            ->filter(fn (ExpenseSettlement $settlement) => ! $companyId || in_array($companyId, [$settlement->from_company_id, $settlement->to_company_id], true))
            ->sortByDesc(fn (ExpenseSettlement $settlement) => $settlement->settled_on->toDateString().' '.($settlement->created_at?->format('Y-m-d H:i:s.u') ?? '').' '.str_pad((string) $settlement->id, 12, '0', STR_PAD_LEFT))
            ->map(fn (ExpenseSettlement $settlement) => [
                'id' => $settlement->id,
                'date' => $settlement->settled_on->toDateString(),
                'settled_at' => $settlement->created_at?->format('d M Y, h:i A'),
                'from_company' => $settlement->fromCompany,
                'to_company' => $settlement->toCompany,
                'amount' => (float) $settlement->amount,
                'settlement_type' => ($statuses[$settlement->id] ?? 'partial') === 'cleared' ? 'full' : 'partial',
                'remaining_balance' => $remaining[$settlement->id] ?? 0.0,
                'payment_mode' => $settlement->payment_mode ?? 'bank_transfer',
                'notes' => $settlement->notes,
                'creator' => $settlement->creator,
            ])
            ->values()
            ->all();
    }

    private function settlementRemainingBalances(Collection $expenses, Collection $settlements): array
    {
        $events = collect();
        foreach ($expenses as $expense) {
            foreach ($expense->allocations as $allocation) {
                if ($allocation->company_id !== $expense->payer_company_id && abs((float) $allocation->share_amount) > 0.0001) {
                    $events->push([
                        'date' => $expense->expense_date->toDateString(),
                        'created_at' => $expense->created_at?->format('Y-m-d H:i:s.u') ?? '',
                        'type' => 'expense',
                        'id' => $expense->id,
                        'from' => $allocation->company_id,
                        'to' => $expense->payer_company_id,
                        'cents' => $this->moneyCents($allocation->share_amount),
                    ]);
                }
            }
        }
        foreach ($settlements as $settlement) {
            $events->push([
                'date' => $settlement->settled_on->toDateString(),
                'created_at' => $settlement->created_at?->format('Y-m-d H:i:s.u') ?? '',
                'type' => 'settlement',
                'id' => $settlement->id,
                'from' => $settlement->from_company_id,
                'to' => $settlement->to_company_id,
                'cents' => -$this->moneyCents($settlement->amount),
            ]);
        }

        $balances = [];
        $remaining = [];
        foreach ($events->sortBy(fn (array $event) => $event['date'].' '.$event['created_at'].' '.($event['type'] === 'expense' ? '0' : '1').' '.str_pad((string) $event['id'], 12, '0', STR_PAD_LEFT)) as $event) {
            $this->applyPairAmount($balances, $event['from'], $event['to'], $event['cents']);
            if ($event['type'] === 'settlement') {
                $key = $this->pairKey($event['from'], $event['to']);
                $remaining[$event['id']] = abs($balances[$key]['cents'] ?? 0) / 100;
            }
        }

        return $remaining;
    }

    private function settlementStatuses(Collection $expenses, Collection $settlements): array
    {
        $events = collect();
        foreach ($expenses as $expense) {
            foreach ($expense->allocations as $allocation) {
                if ($allocation->company_id !== $expense->payer_company_id && abs((float) $allocation->share_amount) > 0.0001) {
                    $events->push([
                        'date' => $expense->expense_date->toDateString(),
                        'created_at' => $expense->created_at?->format('Y-m-d H:i:s.u') ?? '',
                        'type' => 'expense',
                        'id' => $expense->id,
                        'from' => $allocation->company_id,
                        'to' => $expense->payer_company_id,
                        'cents' => $this->moneyCents($allocation->share_amount),
                    ]);
                }
            }
        }
        foreach ($settlements as $settlement) {
            $events->push([
                'date' => $settlement->settled_on->toDateString(),
                'created_at' => $settlement->created_at?->format('Y-m-d H:i:s.u') ?? '',
                'type' => 'settlement',
                'id' => $settlement->id,
                'from' => $settlement->from_company_id,
                'to' => $settlement->to_company_id,
                'cents' => -$this->moneyCents($settlement->amount),
            ]);
        }

        $balances = [];
        $statuses = [];
        foreach ($events->sortBy(fn (array $event) => $event['date'].' '.$event['created_at'].' '.($event['type'] === 'expense' ? '0' : '1').' '.str_pad((string) $event['id'], 12, '0', STR_PAD_LEFT)) as $event) {
            $this->applyPairAmount($balances, $event['from'], $event['to'], $event['cents']);
            if ($event['type'] === 'settlement') {
                $key = $this->pairKey($event['from'], $event['to']);
                $statuses[$event['id']] = ($balances[$key]['cents'] ?? 0) === 0 ? 'cleared' : 'partial';
            }
        }

        return $statuses;
    }

    private function expensePayload(SharedExpense $expense, User $user): array
    {
        return [
            'type' => $expense->entry_type,
            'id' => $expense->id,
            'date' => $expense->expense_date->toDateString(),
            'allocation_scope' => $expense->allocation_scope,
            'payer_company' => $expense->payerCompany,
            'purchaser_name' => $expense->purchaser_name,
            'description' => $expense->description,
            'amount' => (float) $expense->amount,
            'notes' => $expense->notes,
            'status' => $expense->status,
            'locked' => (bool) $expense->locked_at,
            'editable' => $user->role === 'super_admin' && $expense->entry_type === 'expense' && $expense->status === 'active' && ! $expense->locked_at,
            'reversible' => $user->role === 'super_admin' && $expense->entry_type === 'expense' && $expense->status === 'active' && (bool) $expense->locked_at,
            'receipt_url' => $expense->receipt_path ? '/api/expenses/'.$expense->id.'/receipt' : null,
            'allocations' => $expense->allocations->map(fn (SharedExpenseAllocation $allocation) => [
                'company' => $allocation->company,
                'percentage' => (float) $allocation->percentage,
                'amount' => (float) $allocation->share_amount,
                'amount_paid' => (float) ($allocation->amount_paid ?? 0),
                'net_effect' => (float) (($allocation->amount_paid ?? 0) - (float) $allocation->share_amount),
                'is_payer' => (float) ($allocation->amount_paid ?? 0) > 0 || $allocation->company_id === $expense->payer_company_id,
            ])->values(),
            'payers' => $expense->allocations->where('amount_paid', '>', 0)->map(fn (SharedExpenseAllocation $allocation) => [
                'company_id' => $allocation->company_id,
                'company_name' => $allocation->company?->name,
                'amount_paid' => (float) $allocation->amount_paid,
            ])->values()->all(),
            'created_by' => $expense->creator,
        ];
    }

    private function settlementPayload(ExpenseSettlement $settlement, string $status): array
    {
        return [
            'type' => 'settlement',
            'id' => $settlement->id,
            'date' => $settlement->settled_on->toDateString(),
            'from_company' => $settlement->fromCompany,
            'to_company' => $settlement->toCompany,
            'amount' => (float) $settlement->amount,
            'notes' => $settlement->notes,
            'status' => $status,
            'created_by' => $settlement->creator,
        ];
    }

    private function summary(Collection $pairs, ?int $companyId, Collection $entries): array
    {
        if (! $companyId) {
            return [
                'total_outstanding' => round($pairs->where('status', 'open')->sum('amount'), 2),
                'open_pairs' => $pairs->where('status', 'open')->count(),
                'cleared_pairs' => $pairs->where('status', 'cleared')->count(),
                'entries' => $entries->count(),
            ];
        }

        $payable = round($pairs->where('debtor_company_id', $companyId)->sum('amount'), 2);
        $receivable = round($pairs->where('creditor_company_id', $companyId)->sum('amount'), 2);

        return [
            'payable' => $payable,
            'receivable' => $receivable,
            'net' => round($receivable - $payable, 2),
            'open_pairs' => $pairs->where('status', 'open')->count(),
        ];
    }

    private function lockAffectedExpenses(ExpenseSettlement $settlement): void
    {
        SharedExpense::query()
            ->where('entry_type', 'expense')
            ->where('status', 'active')
            ->whereNull('locked_at')
            ->whereDate('expense_date', '<=', $settlement->settled_on)
            ->where(function ($query) use ($settlement) {
                $query->where(function ($query) use ($settlement) {
                    $query->where('payer_company_id', $settlement->to_company_id)
                        ->whereHas('allocations', fn ($query) => $query->where('company_id', $settlement->from_company_id)->where('share_amount', '!=', 0));
                })->orWhere(function ($query) use ($settlement) {
                    $query->where('payer_company_id', $settlement->from_company_id)
                        ->whereHas('allocations', fn ($query) => $query->where('company_id', $settlement->to_company_id)->where('share_amount', '!=', 0));
                });
            })
            ->update(['locked_at' => now()]);
    }

    private function applyPairAmount(array &$balances, int $fromCompanyId, int $toCompanyId, int $cents): void
    {
        $key = $this->pairKey($fromCompanyId, $toCompanyId);
        $firstId = min($fromCompanyId, $toCompanyId);
        $secondId = max($fromCompanyId, $toCompanyId);
        $balances[$key] ??= ['first_id' => $firstId, 'second_id' => $secondId, 'cents' => 0];
        $balances[$key]['cents'] += $fromCompanyId === $firstId ? $cents : -$cents;
    }

    private function pairKey(int $firstCompanyId, int $secondCompanyId): string
    {
        return min($firstCompanyId, $secondCompanyId).':'.max($firstCompanyId, $secondCompanyId);
    }

    private function assertConfigured(Collection $companies): void
    {
        abort_if($companies->isEmpty(), 422, 'Add active companies before entering expenses.');
        abort_unless($companies->sum(fn (Company $company) => $this->percentageBasisPoints($company->expense_percentage)) === 10000, 422, 'Configure active company expense percentages to total 100% first.');
    }

    private function assertEditable(SharedExpense $expense): void
    {
        abort_unless($expense->entry_type === 'expense' && $expense->status === 'active' && ! $expense->locked_at, 422, 'This expense is locked. Reverse it to make a correction.');
    }

    private function percentageBasisPoints(float|string $percentage): int
    {
        return (int) round((float) $percentage * 100, 0, PHP_ROUND_HALF_UP);
    }

    public function gujaratiCompanySummary(Collection $expenses, Collection $pairs, ?int $userCompanyId = null): array
    {
        $activeCompanies = Company::where('active', true)->orderBy('id')->get();
        $totalSpent = (float) $expenses->sum('amount');

        $companyBreakdown = $activeCompanies->map(function (Company $company) use ($expenses, $pairs, $totalSpent, $userCompanyId) {
            $paid = (float) $expenses->where('payer_company_id', $company->id)->sum('amount');
            $pct = (float) $company->expense_percentage;
            $fairShare = round($totalSpent * ($pct / 100.0), 2);
            $receivable = (float) $pairs->where('creditor_company_id', $company->id)->where('status', 'open')->sum('amount');
            $payable = (float) $pairs->where('debtor_company_id', $company->id)->where('status', 'open')->sum('amount');
            $netOpen = round($receivable - $payable, 2);

            $statusText = '';
            $statusType = 'settled';
            if ($netOpen > 0) {
                $statusType = 'receivable';
                $statusText = '₹' . number_format($netOpen, 2) . ' લેવાના બાકી છે';
            } elseif ($netOpen < 0) {
                $statusType = 'payable';
                $statusText = '₹' . number_format(abs($netOpen), 2) . ' આપવાના બાકી છે';
            } else {
                $statusType = 'settled';
                $statusText = 'હિસાબ સરભર છે (0 બાકી)';
            }

            return [
                'company_id' => $company->id,
                'name' => $company->name,
                'percentage' => $pct,
                'total_paid' => $paid,
                'total_paid_formatted' => number_format($paid, 2),
                'fair_share' => $fairShare,
                'fair_share_formatted' => number_format($fairShare, 2),
                'receivable' => $receivable,
                'payable' => $payable,
                'net_balance' => $netOpen,
                'status_type' => $statusType,
                'status_text' => $statusText,
                'is_current_company' => $userCompanyId && (int)$userCompanyId === (int)$company->id,
            ];
        })->values()->all();

        $openPairs = $pairs->where('status', 'open')->values()->map(function (array $pair) {
            $debtor = $pair['debtor_company']['name'] ?? 'કંપની';
            $creditor = $pair['creditor_company']['name'] ?? 'કંપની';
            $amt = number_format((float) $pair['amount'], 2);
            return [
                'debtor_name' => $debtor,
                'creditor_name' => $creditor,
                'amount' => (float) $pair['amount'],
                'sentence_gu' => "{$debtor} પાસેથી {$creditor} ને ₹{$amt} લેવાના પેન્ડિંગ છે.",
            ];
        })->all();

        return [
            'total_spent' => $totalSpent,
            'total_spent_formatted' => number_format($totalSpent, 2),
            'companies' => $companyBreakdown,
            'pending_settlements' => $openPairs,
        ];
    }

    private function moneyCents(float|string $amount): int
    {
        return (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
    }
}
