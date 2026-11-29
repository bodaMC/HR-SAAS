<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Master data only. Phase 3.5: no employee roster, no employee identifiers and no notes, ever. People appear only through the
 * project team endpoints, which apply the same visibility rules as every other project read.
 *
 * @mixin Project
 */
class ProjectResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'code' => $this->code,
            'name' => $this->name,
            'name_ar' => $this->name_ar,
            'client' => $this->client,
            'project_type' => $this->project_type,
            'location' => $this->location,
            'description' => $this->description,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->expected_end_date?->format('Y-m-d'),
            'actual_end_date' => $this->actual_end_date?->format('Y-m-d'),
            'status' => $this->status,
            'is_active' => $this->is_active,
        ];
    }
}
