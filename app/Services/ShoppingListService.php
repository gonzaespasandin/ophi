<?php

namespace App\Services;

use App\Models\Profile;
use App\Models\ShoppingListItem;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Las listas de compras que ve una cuenta: la propia y la de cada cuenta que
 * le compartió un perfil (la familia compra con la misma lista).
 */
class ShoppingListService
{
    public const MAX_ITEMS = 200;

    /** @return Collection<int, int> ids de las cuentas cuyas listas ve */
    public function ownersVisibleTo(User $user): Collection
    {
        $sharedOwners = Profile::whereHas('sharedUsers', fn ($query) => $query->where('users.id', $user->id))
            ->pluck('owner_id');

        return collect([$user->id])->merge($sharedOwners)->map(fn ($id) => (int) $id)->unique()->values();
    }

    public function canAccess(User $user, int $ownerId): bool
    {
        return $this->ownersVisibleTo($user)->contains($ownerId);
    }

    /** @return array<int, array<string, mixed>> */
    public function listsFor(User $user): array
    {
        $owners = $this->ownersVisibleTo($user);
        $names = User::whereIn('id', $owners)->pluck('name', 'id');
        $items = ShoppingListItem::with(['product.brand', 'product.ingredients.parents', 'addedBy:id,name'])
            ->whereIn('owner_id', $owners)
            ->orderBy('checked')
            ->orderByDesc('id')
            ->get()
            ->groupBy('owner_id');

        return $owners->map(fn ($ownerId) => [
            'owner_id' => $ownerId,
            'owner_name' => $names[$ownerId] ?? null,
            'mine' => $ownerId === (int) $user->id,
            'items' => ($items[$ownerId] ?? collect())->map(fn ($item) => $this->payload($item, $user))->values(),
        ])->values()->all();
    }

    /** Si el producto está pendiente en alguna de las listas que ve la cuenta. */
    public function contains(User $user, int $productId): bool
    {
        return ShoppingListItem::whereIn('owner_id', $this->ownersVisibleTo($user))->where('product_id', $productId)->where('checked', false)->exists();
    }

    /** Lo saca de las listas que ve la cuenta (tocar otra vez "Lista" en la ficha o el escáner). */
    public function removeProduct(User $user, int $productId): int
    {
        return ShoppingListItem::whereIn('owner_id', $this->ownersVisibleTo($user))->where('product_id', $productId)->where('checked', false)->delete();
    }

    /** Agrega un producto de la base; si ya está pendiente, devuelve ese. */
    public function add(User $user, int $ownerId, ?int $productId, ?string $text): ShoppingListItem
    {
        if ($productId) {
            $existing = ShoppingListItem::where('owner_id', $ownerId)->where('product_id', $productId)->where('checked', false)->first();
            if ($existing) {
                return $existing;
            }
        }

        abort_if(ShoppingListItem::where('owner_id', $ownerId)->count() >= self::MAX_ITEMS, 422, 'La lista ya tiene '.self::MAX_ITEMS.' cosas: borrá las tachadas para sumar más');

        return ShoppingListItem::create([
            'owner_id' => $ownerId,
            'product_id' => $productId,
            'text' => $productId ? null : trim((string) $text),
            'added_by' => $user->id,
        ]);
    }

    /** @return array<string, mixed> */
    public function payload(ShoppingListItem $item, User $viewer): array
    {
        $item->loadMissing(['product.brand', 'product.ingredients.parents', 'addedBy:id,name']);

        return [
            'id' => $item->id,
            'owner_id' => (int) $item->owner_id,
            'product' => $item->product,
            'text' => $item->text,
            'checked' => (bool) $item->checked,
            'added_by_name' => $item->added_by && (int) $item->added_by !== (int) $viewer->id ? $item->addedBy?->name : null,
        ];
    }
}
