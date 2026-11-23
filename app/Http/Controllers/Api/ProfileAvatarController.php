<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Profile;
use App\Services\ProfileAvatarService;
use App\Services\ProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProfileAvatarController extends Controller
{
    public function __construct(
        private ProfileAvatarService $avatars,
        private ProfileService $profiles,
    ) {}

    public function store(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'image' => 'required|file|image|mimes:jpeg,jpg,png,webp|max:5120|dimensions:min_width=64,min_height=64,max_width=6000,max_height=6000',
        ], [
            'image.required' => 'Elegí una foto',
            'image.image' => 'El archivo tiene que ser una foto',
            'image.mimes' => 'La foto tiene que ser JPG, PNG o WebP',
            'image.max' => 'La foto no puede pesar más de 5 MB',
            'image.dimensions' => 'La foto es demasiado chica o demasiado grande',
        ]);

        $profile = $this->owned($id);

        try {
            $this->avatars->store($profile, $request->file('image'));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Foto guardada',
            'profile' => $this->profiles->payload($profile->fresh('ingredients')),
        ]);
    }

    public function show(int $id): BinaryFileResponse
    {
        $profile = Profile::query()
            ->where(function ($query) {
                $query->where('owner_id', Auth::id())
                    ->orWhere('user_id', Auth::id())
                    ->orWhereHas('sharedUsers', fn ($shared) => $shared->where('users.id', Auth::id()));
            })
            ->findOrFail($id);

        abort_unless($this->avatars->exists($profile->avatar), 404);

        // La URL cambia con cada foto nueva, así que se puede guardar para siempre.
        return response()->file($this->avatars->absolutePath($profile->avatar), [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $profile = $this->owned($id);
        $this->avatars->remove($profile);

        return response()->json([
            'message' => 'Foto eliminada',
            'profile' => $this->profiles->payload($profile->fresh('ingredients')),
        ]);
    }

    private function owned(int $id): Profile
    {
        return Profile::where('owner_id', Auth::id())->findOrFail($id);
    }
}
