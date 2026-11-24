<?php

namespace App\Services;

use App\Models\Favorite;
use App\Models\Notification;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Favoritos: el usuario guarda productos y, si después cambia su lista de
 * ingredientes (por una corrección o un cambio de receta), se le avisa para
 * que lo vuelva a revisar.
 */
class FavoriteService
{
    public function add(User $user, Product $product): Favorite
    {
        return Favorite::updateOrCreate(
            ['user_id' => $user->id, 'product_id' => $product->id],
            ['ingredients_fingerprint' => $this->fingerprint($product)],
        );
    }

    public function remove(User $user, int $productId): void
    {
        Favorite::where('user_id', $user->id)->where('product_id', $productId)->delete();
    }

    public function isFavorite(?User $user, Product $product): bool
    {
        return $user !== null && Favorite::where('user_id', $user->id)->where('product_id', $product->id)->exists();
    }

    /** @return Collection<int, Product> */
    public function products(User $user): Collection
    {
        return Favorite::with(['product.brand', 'product.ingredients.parents'])
            ->where('user_id', $user->id)
            ->latest()
            ->get()
            ->pluck('product')
            ->filter()
            ->values();
    }

    /**
     * Se llama cada vez que cambian los ingredientes de un producto. Avisa a
     * quienes lo tienen en favoritos con otra lista y devuelve a cuántos.
     */
    public function ingredientsChanged(Product $product): int
    {
        $fingerprint = $this->fingerprint($product->fresh());
        $stale = Favorite::where('product_id', $product->id)->where('ingredients_fingerprint', '!=', $fingerprint)->get();
        if ($stale->isEmpty()) {
            return 0;
        }

        $notification = Notification::create([
            'kind' => 'ingredients_changed',
            'product_id' => $product->id,
            'title' => "Cambiaron los ingredientes de {$product->name}",
            'body' => 'Está en tus favoritos: revisá si sigue siendo apto para tus perfiles.',
            'date' => now(),
        ]);
        app(NotificationService::class)->deliver($notification, $stale->pluck('user_id')->all());
        Favorite::whereIn('id', $stale->pluck('id'))->update(['ingredients_fingerprint' => $fingerprint]);

        return $stale->count();
    }

    /** Los ingredientes del producto (con si son traza), en un hash estable. */
    public function fingerprint(Product $product): string
    {
        $items = $product->ingredients()->get()
            ->map(fn ($ingredient) => $ingredient->id.':'.(int) ($ingredient->pivot?->is_trace ?? 0))
            ->sort()
            ->implode(',');

        return hash('sha256', $items);
    }
}
