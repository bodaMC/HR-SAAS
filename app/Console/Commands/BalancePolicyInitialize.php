<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\PolicyPreset;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BalancePolicyInitialize extends Command
{
    protected $signature = 'balances:initialize {company : Explicit tenant ID} {actor : Authorized tenant user ID} {--preset=misrconsult} {--from=} {--reason=} {--confirm : Apply the reviewed preview} {--retrospective : Explicit historical cutover}';

    protected $description = 'Preview or initialize a tenant-owned balance preset; never infer a tenant from its name.';

    public function handle(BalancePolicyService $policies, TenantContext $context): int
    {
        $previous = $context->get();
        $level = DB::transactionLevel();
        try {
            $company = Company::withoutGlobalScopes()->findOrFail($this->argument('company'));
            $actor = User::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($this->argument('actor'));
            $context->set($company);
            DB::beginTransaction();
            $result = (function () use ($actor, $policies) {
                $policies->authorize($actor, 'balances.policies.manage', true);
                $key = (string) $this->option('preset');
                abort_unless(config('balance_presets.templates.'.$key), 422, 'Unknown preset.');
                $preset = PolicyPreset::where('company_id', $actor->company_id)->where('key', $key)->first();
                $created = ! $preset;
                $preset ??= $policies->savePreset($actor, null, ['key' => $key, 'name' => config('balance_presets.templates.'.$key.'.name'), 'name_ar' => config('balance_presets.templates.'.$key.'.name_ar'), 'template_key' => $key]);
                $result = $policies->apply($actor, $preset->id, ['effective_from' => $this->option('from'), 'reason' => $this->option('reason'), 'confirm' => (bool) $this->option('confirm'), 'retrospective' => (bool) $this->option('retrospective')]);

                return $result + ['preset_created' => $created];
            })();
            $this->option('confirm') ? DB::commit() : DB::rollBack();
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > $level) {
                DB::rollBack($level);
            }
            if ($e instanceof ValidationException) {
                foreach (array_merge(...array_values($e->errors())) as $message) {
                    $this->error($message);
                }
            } elseif ($e instanceof HttpException) {
                $this->error($e->getMessage() ?: 'The tenant or actor is not authorized for this operation. Check the tenant role and retrospective permission.');
            } else {
                report($e);
                $this->error('Initialization failed. Check the local application log for details.');
            }

            return self::FAILURE;
        } finally {
            $previous ? $context->set($previous) : $context->clear();
        }
    }
}
