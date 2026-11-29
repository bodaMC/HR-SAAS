<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;
use App\Rbac\PermissionResolver;

class ProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return PermissionResolver::has($user, 'projects.view.any');
    }

    public function view(User $user, Project $project): bool
    {
        return $this->viewAny($user) && $user->company_id === $project->company_id;
    }

    public function create(User $user): bool
    {
        return PermissionResolver::has($user, 'projects.create');
    }

    public function update(User $user, Project $project): bool
    {
        return PermissionResolver::has($user, 'projects.edit.any')
            && $user->company_id === $project->company_id;
    }

    public function delete(User $user, Project $project): bool
    {
        return PermissionResolver::has($user, 'projects.delete')
            && $user->company_id === $project->company_id;
    }

    public function manageMembers(User $user, Project $project): bool
    {
        return $user->company_id === $project->company_id && PermissionResolver::has($user, 'projects.members.manage.any');
    }
}
