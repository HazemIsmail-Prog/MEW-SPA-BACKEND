<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ProjectResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReportController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $projects = $request->user()->projects()
            ->when(filled($validated['search'] ?? null), fn (Builder $query) => $query->where('name', 'like', '%'.$validated['search'].'%'))
            ->orderBy('projects.name')
            ->get();

        return ProjectResource::collection($projects);
    }
}
