<?php

namespace App\Support\Reports;

use App\Models\Branch;
use App\Services\BranchAccessService;
use App\Support\BranchInventory;
use Illuminate\Http\Request;

class BranchReportScope
{
    public function __construct(
        public readonly int $businessId,
        public readonly Branch $branch,
    ) {
    }

    public static function current(int $businessId): self
    {
        return new self($businessId, BranchInventory::activeBranch($businessId));
    }

    public static function selected(Request $request, int $businessId): array
    {
        $selected = $request->validate(['branch_id' => ['nullable', 'integer']])['branch_id'] ?? null;
        $active = self::current($businessId);
        $branches = BranchInventory::branchesEnabled($businessId)
            ? app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId)
            : collect([$active->branch]);
        $branch = $selected !== null ? $branches->firstWhere('id', (int) $selected) : $active->branch;
        abort_unless($branch, 403);

        return [new self($businessId, $branch), $branches->pluck('name', 'id')];
    }

    public function apply($query, string $column = 'branch_id'): void
    {
        $query->where($column, $this->branch->id);
    }

    public function payload(): array
    {
        return [
            'id' => $this->branch->id,
            'name' => $this->branch->name,
            'code' => $this->branch->code,
        ];
    }
}
