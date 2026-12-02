<?php

namespace App\Console\Commands;

use App\Approval\ApprovalRequestType;
use App\Approval\ApprovalRouteService;
use App\Approval\ApprovalRouteSuggester;
use App\Models\ApprovalRoute;
use App\Models\Company;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Phase 4.1.D: initialize a tenant's approval routes from the approved routing template.
 *
 * The tenant is chosen explicitly by id: no company name or company id is built into the application. The
 * command is repeatable, never overwrites a route that already exists, and can be previewed with --dry-run.
 * It reports what the organization cannot currently resolve instead of quietly configuring a route that would
 * strand requests.
 */
class ApprovalInitialize extends Command
{
    protected $signature = 'approvals:initialize
        {--company= : Company id (required)}
        {--executive-position= : Organization position id used for the department-manager step}
        {--dry-run : Show what would be configured without writing anything}';

    protected $description = 'Configure the approved approval routing template for one tenant. Repeatable, never overwrites, reports unresolved positions.';

    public function handle(ApprovalRouteSuggester $suggester, ApprovalRouteService $routes, AuditLogger $audit): int
    {
        $companyId = $this->option('company');
        if (! $companyId || ! ctype_digit((string) $companyId)) {
            $this->error('Pass the tenant explicitly: --company=<company id>.');

            return self::FAILURE;
        }

        $company = Company::query()->find((int) $companyId);
        if (! $company) {
            $this->error("No tenant with id {$companyId}.");

            return self::FAILURE;
        }

        $executivePositionId = $this->option('executive-position');
        if ($executivePositionId !== null && ! ctype_digit((string) $executivePositionId)) {
            $this->error('--executive-position must be an organization position id.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $context = app(TenantContext::class);
        $previous = $context->get();
        $context->set($company);

        try {
            $actor = new User;
            $actor->company_id = $company->id;

            $created = [];
            $skipped = [];
            $diagnostics = [];

            foreach (ApprovalRequestType::ALL as $type) {
                if (ApprovalRoute::forType((int) $company->id, $type)) {
                    $skipped[] = $type;

                    continue;
                }

                $preview = $suggester->suggest((int) $company->id, $type, $executivePositionId ? (int) $executivePositionId : null);
                $diagnostics[$type] = $preview['diagnostics'];
                $created[] = $type;

                if (! $dryRun) {
                    $routes->save(
                        $actor,
                        $type,
                        $preview['steps'],
                        true,
                        24,
                        24,
                        'initialized',
                    );
                }
            }

            $this->line($dryRun ? 'Dry run. Nothing was written.' : 'Approval routes configured.');
            $this->line('Configured: '.($created === [] ? 'none' : implode(', ', $created)));
            $this->line('Already configured, left unchanged: '.($skipped === [] ? 'none' : implode(', ', $skipped)));

            foreach ($diagnostics as $type => $items) {
                foreach ($items as $item) {
                    $this->warn("Unresolved for {$type}: {$item['code']}".($item['count'] !== null ? " ({$item['count']})" : ''));
                }
            }

            if ($executivePositionId === null) {
                $this->warn('No --executive-position was given: the department-manager step has no position yet and will ask HR to resolve it until one is set in Approval Workflow Settings.');
            }

            if (! $dryRun && $created !== []) {
                $audit->record('approval_route.initialized', $company, null, ['request_types' => $created], $actor);
            }

            return self::SUCCESS;
        } finally {
            $context->set($previous);
        }
    }
}
