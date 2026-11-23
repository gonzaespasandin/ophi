<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductSubmission;
use App\Models\User;
use App\Support\JpegImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Productos que cargan los usuarios: se guardan las fotos, el OCR lee los
 * ingredientes y el usuario ve un resultado provisional hasta que un
 * administrador lo aprueba.
 */
class ProductSubmissionService
{
    private const DISK = 'local';

    public function __construct(
        private OcrService $ocr,
        private ProductIngredientSyncService $ingredients,
        private CompatibilityService $compatibility,
        private CatalogService $catalog,
    ) {}

    public function submit(User $user, array $data, UploadedFile $ingredientsImage, ?UploadedFile $frontImage): ProductSubmission
    {
        $items = null;
        try {
            $items = $this->ocr->extractIngredientsFromImage($ingredientsImage);
        } catch (Throwable $exception) {
            // Sin OCR la carga igual sirve: el administrador lee la foto.
            report($exception);
        }

        return ProductSubmission::create([
            'user_id' => $user->id,
            'barcode' => $data['barcode'],
            'name' => trim($data['name']),
            'brand' => trim($data['brand']),
            'ingredients_image' => $this->storePhoto($ingredientsImage, 'ingredientes'),
            'front_image' => $frontImage ? $this->storePhoto($frontImage, 'frente') : null,
            'ingredients' => $items,
            'status' => 'pending',
        ]);
    }

    /**
     * Lo que ve el usuario: los ingredientes leídos, cuáles reconoce ophi y el
     * resultado para cada uno de sus perfiles.
     */
    public function analysis(ProductSubmission $submission, User $user): array
    {
        $items = $submission->ingredients === null ? [] : $this->ingredients->normalizedItems($submission->ingredients);
        $names = array_column($items, 'name');
        $known = $names === []
            ? collect()
            : Ingredient::with('parents')->whereIn('name', $names)->get()->keyBy(fn ($ingredient) => $ingredient->name);
        $traces = collect($items)->filter(fn ($item) => $item['is_trace'])->pluck('name')->flip();

        $profiles = $user->visibleProfiles()->with('ingredients')->get();
        $compatibility = $this->compatibility->forProfiles(
            $profiles,
            $known->values(),
            fn ($ingredient) => $traces->has($ingredient->name),
        );

        return [
            'id' => $submission->id,
            'status' => $submission->status,
            'barcode' => $submission->barcode,
            'name' => $submission->name,
            'brand' => $submission->brand,
            'ocr_read' => $submission->ingredients !== null && $items !== [],
            'ingredients' => array_map(fn ($item) => [
                'name' => $item['name'],
                'is_trace' => $item['is_trace'],
                'known' => $known->has($item['name']),
            ], $items),
            'unknown_count' => count(array_filter($items, fn ($item) => ! $known->has($item['name']))),
            'compatibility' => $profiles->map(fn ($profile) => [
                'profile_id' => $profile->id,
                ...$compatibility[$profile->id],
            ])->values(),
        ];
    }

    /**
     * El administrador aprueba la carga: se crea el producto con lo que revisó.
     *
     * @param array{name: string, brand: string, category: string, ingredients: array} $data
     */
    public function approve(ProductSubmission $submission, User $admin, array $data): Product
    {
        return DB::transaction(function () use ($submission, $admin, $data) {
            $product = $this->catalog->createFromAdminScanner($submission->barcode, [
                'name' => $data['name'],
                'brand' => $data['brand'],
                'category' => $data['category'],
            ]);
            if ($data['ingredients'] !== []) {
                $product = $this->catalog->saveIngredients($submission->barcode, $data['ingredients']);
            }

            $submission->update([
                'status' => 'approved',
                'product_id' => $product->id,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            // Otras cargas pendientes del mismo código quedan resueltas con esta.
            ProductSubmission::where('barcode', $submission->barcode)
                ->where('status', 'pending')
                ->update(['status' => 'approved', 'product_id' => $product->id, 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);

            return $product;
        });
    }

    public function reject(ProductSubmission $submission, User $admin, ?string $note): void
    {
        $submission->update([
            'status' => 'rejected',
            'reviewed_by' => $admin->id,
            'review_note' => $note,
            'reviewed_at' => now(),
        ]);
    }

    public function photoPath(?string $path): ?string
    {
        if (! $path || ! str_starts_with($path, 'submissions/') || ! Storage::disk(self::DISK)->exists($path)) {
            return null;
        }

        return Storage::disk(self::DISK)->path($path);
    }

    private function storePhoto(UploadedFile $image, string $kind): string
    {
        $path = sprintf('submissions/%s-%s.jpg', Str::uuid(), $kind);
        Storage::disk(self::DISK)->put($path, JpegImage::fit((string) file_get_contents($image->getRealPath()), 2048));

        return $path;
    }
}
