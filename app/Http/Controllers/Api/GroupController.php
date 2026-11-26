<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Services\GroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Grupos de personas: el Hogar, grupos fijos y eventos con fecha de fin. */
class GroupController extends Controller
{
    public function __construct(private readonly GroupService $groups) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->groups->list($request->user()));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:40',
            'kind' => 'required|in:group,event',
            'ends_at' => 'required_if:kind,event|nullable|date',
            'profile_ids' => 'array',
            'profile_ids.*' => 'integer',
            'is_active' => 'sometimes|boolean',
        ], [
            'name.required' => 'Ponele un nombre.',
            'ends_at.required_if' => 'Un evento necesita una fecha de fin.',
        ]);
        $group = $this->groups->create($request->user(), $data);

        return response()->json($this->groups->payload($group), 201);
    }

    public function update(Request $request, Group $group): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:40',
            'ends_at' => 'sometimes|nullable|date',
            'profile_ids' => 'sometimes|array',
            'profile_ids.*' => 'integer',
            'is_active' => 'sometimes|boolean',
        ]);

        return response()->json($this->groups->payload($this->groups->update($request->user(), $group, $data)));
    }

    public function destroy(Request $request, Group $group): JsonResponse
    {
        $this->groups->delete($request->user(), $group);

        return response()->json(['message' => 'Grupo borrado']);
    }

    /** Los grupos que cuentan al escanear (el selector del escáner). */
    public function active(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => 'present|array', 'ids.*' => 'integer']);
        $this->groups->setActive($request->user(), $data['ids']);

        return response()->json($this->groups->list($request->user()));
    }
}
