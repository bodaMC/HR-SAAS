<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Projects\AssignProjectEmployeesRequest;
use App\Http\Requests\Api\V1\Projects\StoreProjectRequest;
use App\Http\Requests\Api\V1\Projects\UpdateProjectRequest;
use App\Http\Resources\Api\V1\ProjectResource;
use App\Models\Project;
use App\Projects\ProjectAccess;
use App\Projects\ProjectBase;
use App\Projects\ProjectReadModel;
use App\Projects\ProjectService;
use App\Rbac\PermissionResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Project master data, lifecycle and the guarded legacy endpoints. Reads never return an employee roster. */
class ProjectController extends Controller
{
    public function __construct(private ProjectService $svc, private ProjectReadModel $read, private ProjectAccess $access) {}

    private function gate(Request $r): void
    {
        if (! $this->access->hasReadCapability($r->user())) {
            throw ProjectBase::deny(403, 'forbidden');
        }
    }

    public function index(Request $request): JsonResponse
    {
        $this->gate($request);

        return response()->json($this->read->list($request->user(), $request->only(['q', 'status', 'page', 'per_page', 'active_only'])));
    }

    public function store(StoreProjectRequest $request): JsonResponse
    {
        $d = $request->validated();
        $d['expected_end_date'] = $d['end_date'] ?? null;
        $p = $this->svc->create($request->user(), $d);

        return response()->json(['data' => $this->read->detail($request->user(), $p->id) ?? $this->mini($p->id)], 201);
    }

    /** An actor who may edit but not view (explicit permission split) still gets the master data of what they just wrote, never team data. */
    private function mini(int $id): array
    {
        return (new ProjectResource(Project::withoutGlobalScopes()->whereNull('deleted_at')->findOrFail($id)))->resolve();
    }

    public function show(Request $request, int $project): JsonResponse
    {
        $this->gate($request);
        $d = $this->read->detail($request->user(), $project);
        if ($d === null) {
            throw ProjectBase::deny(404, 'not_found');
        }

        return response()->json(['data' => $d]);
    }

    public function update(UpdateProjectRequest $request, int $project): JsonResponse
    {
        $d = $request->validated();
        if (array_key_exists('end_date', $d)) {
            $d['expected_end_date'] = $d['end_date'];
        }
        $this->svc->update($request->user(), $project, $d);

        return response()->json(['data' => $this->read->detail($request->user(), $project) ?? $this->mini($project)]);
    }

    public function transitionPreview(Request $request, int $project): JsonResponse
    {
        $a = $request->validate(['action' => ['required', 'string']]);

        return response()->json(['data' => $this->svc->previewTransition($request->user(), $project, $a['action'])]);
    }

    public function transitionConfirm(Request $request, int $project): JsonResponse
    {
        $a = $request->validate(['action' => ['required', 'string'], 'version' => ['required', 'string'], 'confirm' => ['required'], 'reason' => ['nullable', 'string'],
            'children_decision' => ['nullable', 'in:complete,cancel'], 'restore_assignment_ids' => ['nullable', 'array'], 'restore_assignment_ids.*' => ['integer']]);
        $this->svc->confirmTransition($request->user(), $project, $a['action'], $a);

        return response()->json(['data' => $this->read->detail($request->user(), $project)]);
    }

    public function removalPreview(Request $request, int $project): JsonResponse
    {
        return response()->json(['data' => $this->svc->previewRemoval($request->user(), $project)]);
    }

    /** Legacy DELETE. Without confirm it answers 409 with the removal preview; with confirm=true it runs the same guarded path (unused drafts only). */
    public function destroy(Request $request, int $project): JsonResponse
    {
        $user = $request->user();
        if (! PermissionResolver::has($user, 'projects.delete')) {
            throw ProjectBase::deny(403, 'forbidden');
        }
        if (! $request->has('confirm')) {
            $prev = $this->svc->previewRemoval($user, $project);

            return response()->json(['message' => __('projects.project_removal_preview_required'), 'code' => 'project_removal_preview_required', 'preview' => $prev], 409);
        }
        $this->svc->confirmRemoval($user, $project, $request->only(['confirm', 'version', 'reason']));

        return response()->json(['message' => 'removed']);
    }

    /** Legacy assign-employees: refused with a pointer to the effective-dated endpoint. It never writes employee_projects or project_engineer_id. */
    public function assignEmployees(AssignProjectEmployeesRequest $request, int $project): JsonResponse
    {
        return response()->json(['message' => __('projects.effective_dated_assignment_required'), 'code' => 'effective_dated_assignment_required', 'use' => "/api/v1/projects/$project/assignments"], 409);
    }
}
