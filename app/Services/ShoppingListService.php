<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Profile;
use App\Models\ShoppingList;
use App\Models\ShoppingListItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Las listas de compras: cada cuenta tiene las suyas (varias, con nombre) y ve
 * las de cada persona de su Hogar. Las propias se crean, renombran y borran;
 * las de su Hogar se ven y se completan (sumar, tachar, reiniciar).
 */
class ShoppingListService
{
    public const MAX_ITEMS = 200;
    public const MAX_LISTS = 20;
    public const DEFAULT_NAME = 'Lista de compras';

    /**
     * Las cuentas cuyas listas ve: la propia y las de las personas de su Hogar.
     *
     * @return Collection<int, int>
     */
    public function ownersVisibleTo(User $user): Collection
    {
        $homeId = Group::where('owner_id', $user->id)->where('kind', Group::HOME)->value('id');
        $homeOwners = $homeId
            ? Profile::whereIn('id', DB::table('group_profile')->where('group_id', $homeId)->pluck('profile_id'))
                ->whereIn('id', $user->visibleProfiles()->pluck('profiles.id'))
                ->whereNotNull('owner_id')
                ->pluck('owner_id')
            : collect();

        return collect([$user->id])->merge($homeOwners)->map(fn ($id) => (int) $id)->unique()->values();
    }

    public function canAccess(User $user, int $ownerId): bool
    {
        return $this->ownersVisibleTo($user)->contains($ownerId);
    }

    /** Una lista que la cuenta ve (propia o de su Hogar); si no, 404. */
    public function visibleList(User $user, int $listId): ShoppingList
    {
        $list = ShoppingList::findOrFail($listId);
        abort_unless($this->canAccess($user, (int) $list->owner_id), 404);

        return $list;
    }

    /** Una lista propia (para renombrarla o borrarla); si no, 404. */
    public function ownList(User $user, int $listId): ShoppingList
    {
        $list = ShoppingList::findOrFail($listId);
        abort_unless((int) $list->owner_id === (int) $user->id, 404);

        return $list;
    }

    /**
     * Todas las listas que ve: las propias primero y después las de su Hogar, cada una con sus productos.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listsFor(User $user): array
    {
        $owners = $this->ownersVisibleTo($user);
        $names = User::whereIn('id', $owners)->pluck('name', 'id');
        $lists = ShoppingList::whereIn('owner_id', $owners)->orderByDesc('updated_at')->orderByDesc('id')->get();
        $items = ShoppingListItem::with(['product.brand', 'product.ingredients.parents', 'addedBy:id,name'])
            ->whereIn('shopping_list_id', $lists->pluck('id'))
            ->orderBy('checked')
            ->orderByDesc('id')
            ->get()
            ->groupBy('shopping_list_id');

        return $lists
            ->sortBy(fn (ShoppingList $list) => (int) $list->owner_id === (int) $user->id ? 0 : 1)
            ->values()
            ->map(fn (ShoppingList $list) => $this->listPayload($list, $user, $names[$list->owner_id] ?? null, $items[$list->id] ?? collect()))
            ->all();
    }

    public function create(User $user, string $name): ShoppingList
    {
        abort_if(ShoppingList::where('owner_id', $user->id)->count() >= self::MAX_LISTS, 422, 'Ya tenés '.self::MAX_LISTS.' listas: borrá alguna para crear otra');

        return ShoppingList::create(['owner_id' => $user->id, 'name' => trim($name)]);
    }

    /** Destilda todo para volver a usarla (la compra de todas las semanas). */
    public function reset(ShoppingList $list): void
    {
        $list->items()->update(['checked' => false]);
        $list->touch();
    }

    /**
     * La lista donde caen los productos sin lista elegida ("Mirá esto", modo lista): la última
     * usada que no está completa; si no hay, una nueva.
     */
    public function defaultList(User $owner): ShoppingList
    {
        $lists = ShoppingList::withCount(['items', 'items as pending_count' => fn ($q) => $q->where('checked', false)])
            ->where('owner_id', $owner->id)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        return $lists->first(fn ($list) => $list->items_count === 0 || $list->pending_count > 0)
            ?? ShoppingList::create(['owner_id' => $owner->id, 'name' => self::DEFAULT_NAME]);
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

    /** Agrega un producto de la base a una lista; si ya está pendiente ahí, devuelve ese. */
    public function add(User $user, ShoppingList $list, int $productId): ShoppingListItem
    {
        $existing = $list->items()->where('product_id', $productId)->where('checked', false)->first();
        if ($existing) {
            return $existing;
        }
        abort_if($list->items()->count() >= self::MAX_ITEMS, 422, 'La lista ya tiene '.self::MAX_ITEMS.' cosas: borrá las tachadas para sumar más');

        $item = ShoppingListItem::create([
            'owner_id' => $list->owner_id,
            'shopping_list_id' => $list->id,
            'product_id' => $productId,
            'added_by' => $user->id,
        ]);
        $list->touch();

        return $item;
    }

    /** @return array<string, mixed> */
    public function listPayload(ShoppingList $list, User $viewer, ?string $ownerName = null, ?Collection $items = null): array
    {
        $items ??= $list->items()->with(['product.brand', 'product.ingredients.parents', 'addedBy:id,name'])->orderBy('checked')->orderByDesc('id')->get();
        $done = $items->where('checked', true)->count();

        return [
            'id' => $list->id,
            'name' => $list->name,
            'owner_id' => (int) $list->owner_id,
            'owner_name' => $ownerName ?? $list->owner?->name,
            'mine' => (int) $list->owner_id === (int) $viewer->id,
            // Todo comprado: la lista se muestra tachada.
            'completed' => $items->isNotEmpty() && $done === $items->count(),
            'items' => $items->map(fn ($item) => $this->payload($item, $viewer))->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function payload(ShoppingListItem $item, User $viewer): array
    {
        $item->loadMissing(['product.brand', 'product.ingredients.parents', 'addedBy:id,name']);

        return [
            'id' => $item->id,
            'owner_id' => (int) $item->owner_id,
            'list_id' => (int) $item->shopping_list_id,
            'product' => $item->product,
            'text' => $item->text,
            'checked' => (bool) $item->checked,
            'added_by_name' => $item->added_by && (int) $item->added_by !== (int) $viewer->id ? $item->addedBy?->name : null,
        ];
    }
}
