<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Profile;
use App\Models\User;
use App\Services\ProfileService;
use App\Services\ProfileSharingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class ProfileSharingController extends Controller
{
    public function __construct(
        private ProfileSharingService $sharing,
        private ProfileService $profiles,
    ) {}

    /** El código vigente (si hay) y con quiénes está compartido. */
    public function show(int $id): JsonResponse
    {
        $profile = $this->owned($id);

        return response()->json($this->state($profile));
    }

    /** Genera un código nuevo (el anterior deja de servir). Compartir es de premium. */
    public function invite(int $id): JsonResponse
    {
        $profile = $this->owned($id);
        $owner = User::with('subscription')->find(Auth::id());
        if (! $owner->isPremium()) {
            return response()->json(['message' => 'Compartir perfiles es parte de premium'], 403);
        }
        $this->sharing->invite($profile);

        return response()->json($this->state($profile->fresh()));
    }

    public function revoke(int $id): JsonResponse
    {
        $profile = $this->owned($id);
        $this->sharing->revoke($profile);

        return response()->json($this->state($profile->fresh()));
    }

    public function removeMember(int $id, int $userId): JsonResponse
    {
        $profile = $this->owned($id);
        $this->sharing->removeMember($profile, $userId);

        return response()->json($this->state($profile));
    }

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:20'], ['code.required' => 'Escribí el código']);

        try {
            $profile = $this->sharing->join(Auth::user(), $data['code']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => "Ahora ves el perfil de {$profile->name}",
            'profile' => $this->profiles->payload($profile->load('ingredients')),
        ]);
    }

    public function leave(int $id): JsonResponse
    {
        $profile = Profile::whereHas('sharedUsers', fn ($query) => $query->where('users.id', Auth::id()))->findOrFail($id);
        $this->sharing->leave(Auth::user(), $profile);

        return response()->json(['message' => "Dejaste de ver el perfil de {$profile->name}"]);
    }

    private function owned(int $id): Profile
    {
        return Profile::where('owner_id', Auth::id())->findOrFail($id);
    }

    private function state(Profile $profile): array
    {
        return [
            'code' => $profile->share_token,
            'members' => $this->sharing->members($profile),
        ];
    }
}
