<?php

use App\Models\BalanceReviewItem;
use App\Services\Leave\BalanceReviewService;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(DatabaseTruncation::class);

test('R13 independent postgres connections serialize competing resolutions of one review item', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires independent PostgreSQL row locks.');
    }
    $w = lc_world();
    app(TenantContext::class)->set($w['c']);
    $item = BalanceReviewItem::withoutGlobalScopes()->create(['uuid' => (string) Str::uuid(), 'company_id' => $w['c']->id, 'kind' => 'closed_year_reconciliation_pending',
        'subject_key' => 'closed-year:'.$w['eEmp']->id.':2025', 'status' => 'open', 'employee_id' => $w['eEmp']->id, 'year' => 2025, 'detail' => ['year' => 2025]]);
    $primary = DB::getDefaultConnection();
    config(['database.connections.competing' => config("database.connections.$primary")]);
    $competing = DB::connection('competing');
    $competing->statement("set lock_timeout = '250ms'");
    DB::transaction(function () use ($item, $competing, $primary) {
        // First resolver holds the row lock inside its open transaction.
        BalanceReviewItem::withoutGlobalScopes()->where('id', $item->id)->lockForUpdate()->firstOrFail();
        DB::setDefaultConnection('competing');
        try {
            $blocked = false;
            try {
                $competing->transaction(fn () => $competing->table('balance_review_items')->where('id', $item->id)->lockForUpdate()->first());
            } catch (QueryException $e) {
                $blocked = str_contains($e->getMessage(), 'lock timeout') || $e->getCode() === '55P03';
            }
            expect($blocked)->toBeTrue();
        } finally {
            DB::setDefaultConnection($primary);
        }
    });
    // After the first transaction commits the item can be resolved exactly once.
    app(BalanceReviewService::class)->resolve($w['hr'], $item->id, null);
    expect(fn () => app(BalanceReviewService::class)->resolve($w['hr'], $item->id, null))->toThrow(HttpException::class);
});
