<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Projects\ProjectAccess;
use App\Projects\ProjectBase;
use App\Projects\ProjectReadModel;
use App\Projects\ProjectStructureService;
use App\Rbac\PermissionResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectStructureController extends Controller
{
    public function __construct(private ProjectStructureService $svc, private ProjectReadModel $read) {}

    private function names(): array
    {
        return ['code' => ['required', 'string', 'max:50'], 'name' => ['required', 'string', 'max:255'], 'name_ar' => ['nullable', 'string', 'max:255']];
    }

    public function createSubproject(Request $r, int $project): JsonResponse
    {
        $v = $r->validate($this->names());

        return response()->json(['data' => ['id' => $this->svc->createSubproject($r->user(), $project, $v)]], 201);
    }

    public function updateSubproject(Request $r, int $project, int $sub): JsonResponse
    {
        $v = $r->validate(['name' => ['sometimes', 'string', 'max:255'], 'name_ar' => ['nullable', 'string', 'max:255'], 'status' => ['sometimes', 'in:planned,active,on_hold,completed,cancelled'], 'subproject_id' => ['prohibited']]);
        $this->svc->updateSubproject($r->user(), $project, $sub, $v);

        return response()->json(['data' => ['id' => $sub]]);
    }

    public function removeSubproject(Request $r, int $project, int $sub): JsonResponse
    {
        $this->svc->removeSubproject($r->user(), $project, $sub);

        return response()->json(['message' => 'removed']);
    }

    public function createPhase(Request $r, int $project): JsonResponse
    {
        $v = $r->validate($this->names() + ['subproject_id' => ['nullable', 'integer'], 'sequence' => ['nullable', 'integer', 'min:0'], 'planned_start' => ['nullable', 'date'], 'planned_end' => ['nullable', 'date']]);

        return response()->json(['data' => ['id' => $this->svc->createPhase($r->user(), $project, $v)]], 201);
    }

    public function updatePhase(Request $r, int $project, int $phase): JsonResponse
    {
        $v = $r->validate(['name' => ['sometimes', 'string', 'max:255'], 'name_ar' => ['nullable', 'string', 'max:255'], 'sequence' => ['sometimes', 'integer', 'min:0'], 'planned_start' => ['nullable', 'date'], 'planned_end' => ['nullable', 'date'],
            'actual_start' => ['nullable', 'date'], 'actual_end' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:1000'], 'status' => ['sometimes', 'in:planned,active,on_hold,completed,cancelled'], 'subproject_id' => ['prohibited']]);
        $this->svc->updatePhase($r->user(), $project, $phase, $v);

        return response()->json(['data' => ['id' => $phase]]);
    }

    public function removePhase(Request $r, int $project, int $phase): JsonResponse
    {
        $this->svc->removePhase($r->user(), $project, $phase);

        return response()->json(['message' => 'removed']);
    }

    public function scopePreview(Request $r, int $project, string $kind, int $scope): JsonResponse
    {
        $v = $r->validate(['action' => ['required', 'in:complete,cancel,reopen']]);

        return response()->json(['data' => $this->svc->previewScope($r->user(), $project, $kind, $scope, $v['action'])]);
    }

    public function scopeConfirm(Request $r, int $project, string $kind, int $scope): JsonResponse
    {
        $v = $r->validate(['action' => ['required', 'in:complete,cancel,reopen'], 'version' => ['required', 'string'], 'confirm' => ['required'], 'reason' => ['nullable', 'string', 'max:500'],
            'restore_assignment_ids' => ['nullable', 'array'], 'restore_assignment_ids.*' => ['integer']]);
        $this->svc->confirmScope($r->user(), $project, $kind, $scope, $v['action'], $v);

        return response()->json(['data' => ['id' => $scope]]);
    }

    public function applyTemplate(Request $r, int $project): JsonResponse
    {
        $v = $r->validate(['template_id' => ['required', 'integer'], 'subproject_id' => ['nullable', 'integer']]);

        return response()->json(['data' => ['phases_created' => $this->svc->applyTemplate($r->user(), $project, $v['template_id'], $v['subproject_id'] ?? null)]], 201);
    }

    private function cfg(Request $r, string $perm): void
    {
        if (! PermissionResolver::has($r->user(), $perm)) {
            throw ProjectBase::deny(403, 'forbidden');
        }
    }

    public function roles(Request $r): JsonResponse
    {
        $u = $r->user();
        if (! app(ProjectAccess::class)->hasReadCapability($u) && ! PermissionResolver::has($u, 'projects.roles.configure')) {
            throw ProjectBase::deny(403, 'forbidden');
        }

        return response()->json($this->read->roles($u));
    }

    public function saveRole(Request $r, ?int $role = null): JsonResponse
    {
        $this->cfg($r, 'projects.roles.configure');
        $v = $r->validate(($role ? ['code' => ['prohibited']] : ['code' => ['required', 'string', 'max:50']]) + ['name' => [$role ? 'sometimes' : 'required', 'string', 'max:255'], 'name_ar' => ['nullable', 'string', 'max:255'],
            'functional_class' => [$role ? 'sometimes' : 'required', 'in:main_manager,additional_manager,deputy_manager,assistant_manager,acting_manager,discipline_lead,coordinator,member'], 'is_active' => ['sometimes', 'boolean']]);

        return response()->json(['data' => ['id' => $this->svc->saveRole($r->user(), $role, $v)]], $role ? 200 : 201);
    }

    public function templates(Request $r): JsonResponse
    {
        $this->cfg($r, 'projects.templates.configure');

        return response()->json($this->read->templates($r->user()));
    }

    public function saveTemplate(Request $r, ?int $template = null): JsonResponse
    {
        $this->cfg($r, 'projects.templates.configure');
        $v = $r->validate(($template ? ['code' => ['prohibited']] : ['code' => ['required', 'string', 'max:50']]) + ['name' => [$template ? 'sometimes' : 'required', 'string', 'max:255'], 'name_ar' => ['nullable', 'string', 'max:255'], 'is_active' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array', 'max:50'], 'items.*.code' => ['required', 'string', 'max:50'], 'items.*.name' => ['required', 'string', 'max:255'], 'items.*.name_ar' => ['nullable', 'string', 'max:255']]);

        return response()->json(['data' => ['id' => $this->svc->saveTemplate($r->user(), $template, $v)]], $template ? 200 : 201);
    }
}
