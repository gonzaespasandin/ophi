<?php

namespace App\Http\Controllers\Api;

use App\Support\CustomTerms;

use App\Exceptions\MainProfileDeletionException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ProfileController extends Controller
{
    public function __construct(private ProfileService $profileService)
    {
    }

    public function get_auth_user_profiles(): JsonResponse
    {
        return response()->json($this->profileService->getAuthUserProfiles());
    }

    public function store(Request $request): JsonResponse
    {
        $user = User::with(['profiles', 'subscription'])->find(Auth::id());
        // Las personas vinculadas también cuentan: la familia es todo lo que se ve.
        $userProfiles = $user->visibleProfiles()->get();

        if (! $user->isPremium() && count($userProfiles) >= 1) {
            return response()->json(['message' => 'Usuario no premium'], 403);
        }

        if ($user->isPremium() && count($userProfiles) >= 10) {
            return response()->json(['message' => 'Máximo de 10 perfiles por usuario'], 403);
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'ingredients' => 'nullable|array',
            'ingredients.*' => 'integer|exists:ingredients,id',
        ], [
            'name.required' => 'El nombre es obligatorio',
            'ingredients.array' => 'Los ingredientes deben ser una lista',
            'ingredients.*.integer' => 'Los ingredientes deben ser identificadores válidos',
            'ingredients.*.exists' => 'Alguno de los ingredientes elegidos no existe',
        ]);

        try {
            $profile = $this->profileService->store($data);

            return response()->json([
                'message' => 'Perfil creado correctamente',
                'profile' => $profile,
            ]);
        } catch (\Exception $e) {
            return response()->json(['errors' => $e->getMessage()], 422);
        }
    }

    /** Ocultar (o volver a mostrar) un perfil para esta cuenta: no cuenta al escanear. */
    public function hide(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['hidden' => 'required|boolean']);
        $user = $request->user();
        abort_unless($user->visibleProfiles()->where('profiles.id', $id)->exists(), 404);
        // Compatibilidad con las versiones que ocultaban perfiles: ahora cuenta al escanear quien está en un grupo activo.
        $groups = app(\App\Services\GroupService::class);
        if ($data['hidden']) {
            $groups->forget($user, $id);
        } else {
            $groups->addToHome($user, $id);
            $groups->home($user)->update(['is_active' => true]);
        }

        return response()->json(['message' => $data['hidden'] ? 'Perfil oculto: no se tiene en cuenta al escanear' : 'El perfil vuelve a contar al escanear', 'hidden' => (bool) $data['hidden']]);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'avatar_color' => 'sometimes|nullable|string|regex:/^#[0-9A-Fa-f]{6}$/',
            'ingredients' => 'sometimes|nullable|array',
            'ingredients.*' => 'integer|exists:ingredients,id',
            'care' => 'sometimes|array',
            'care.*' => 'integer|in:0,1',
            'custom_terms' => 'sometimes|nullable|array|max:'.CustomTerms::MAX,
            'custom_terms.*' => 'string|max:'.CustomTerms::MAX_LENGTH,
        ], [
            'name.required' => 'El nombre es obligatorio',
            'avatar_color.regex' => 'El color no tiene un formato válido',
            'care.*.in' => 'La sensibilidad no es válida',
            'custom_terms.max' => 'Podés agregar hasta '.CustomTerms::MAX.' ingredientes propios',
            'custom_terms.*.max' => 'Cada ingrediente propio puede tener hasta '.CustomTerms::MAX_LENGTH.' letras',
            'ingredients.array' => 'Los ingredientes deben ser una lista',
            'ingredients.*.integer' => 'Los ingredientes deben ser identificadores válidos',
            'ingredients.*.exists' => 'Alguno de los ingredientes elegidos no existe',
        ]);

        $profile = $this->profileService->update($id, $data);

        return response()->json([
            'message' => 'Perfil guardado',
            'profile' => $profile,
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        try {
            $this->profileService->destroy($id);
        } catch (MainProfileDeletionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Perfil eliminado']);
    }
}
