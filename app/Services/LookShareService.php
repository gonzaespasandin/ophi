<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Notification;
use App\Models\Product;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Interacción entre cuentas desde el escáner:
 * - "Mirá esto": un producto escaneado a personas con cuenta (con precio y una
 *   frase opcionales); a cada una le llega como un escaneo propio y contesta
 *   con una reacción predefinida.
 * - "Voy al súper" (modo lista del escáner): aviso a las cuentas del Hogar para
 *   que sumen a su lista lo que falte (quien va al súper ve sus listas).
 */
class LookShareService
{
    public const PHRASES = [
        'buy_one' => '¿Te compro uno?',
        'try' => '¿Querés probarlo?',
        'bring' => '¿Llevo uno?',
        'look' => 'Mirá esto',
    ];

    public const REACTIONS = [
        'yes' => '¡Sí, dale!',
        'no' => 'No, gracias',
        'have' => 'Ya tengo',
        'love' => '¡Me encanta!',
        'later' => 'Otro día',
    ];

    /** Las respuestas que suman el producto a la lista de compras de quien lo mandó. */
    public const POSITIVE = ['yes', 'love'];

    /** Entre dos avisos de "Voy al súper" pasan al menos estos minutos. */
    public const AT_STORE_COOLDOWN_MINUTES = 30;

    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * @param array<int, int> $recipientIds cuentas (usuarios) de las personas elegidas
     * @return int a cuántas les llegó
     */
    public function share(User $sender, Product $product, array $recipientIds, ?float $price, ?string $phrase): int
    {
        $recipientIds = array_values(array_unique(array_map('intval', $recipientIds)));
        $allowed = $this->contactIds($sender);
        if (! $recipientIds || array_diff($recipientIds, $allowed)) {
            throw ValidationException::withMessages(['recipient_ids' => 'Elegí personas con cuenta entre las tuyas.']);
        }

        $headline = $phrase ? self::PHRASES[$phrase] : 'Mirá esto';
        $body = trim($product->name.($product->brand?->name ? ' · '.$product->brand->name : '').($price !== null ? ' · $'.$this->money($price) : ''));
        foreach ($recipientIds as $id) {
            // Uno por persona: cada una guarda su respuesta.
            $this->notifications->send($id, 'look_this', "{$sender->name}: {$headline}", $body, [
                'user_id' => $sender->id,
                'from_name' => $sender->name,
                'phrase' => $phrase,
                'price' => $price,
            ], $product->id);
        }

        return count($recipientIds);
    }

    /** Quien recibió "Mirá esto" contesta: le llega a quien lo mandó. */
    public function react(User $user, Notification $notification, string $reaction): Notification
    {
        $mine = $notification->kind === 'look_this'
            && $notification->users()->where('users.id', $user->id)->exists();
        abort_unless($mine, 404);
        $data = $notification->data ?? [];
        if (! empty($data['reaction'])) {
            throw ValidationException::withMessages(['reaction' => 'Ya contestaste.']);
        }
        $notification->update(['data' => array_merge($data, ['reaction' => $reaction])]);

        $product = $notification->product_id ? Product::find($notification->product_id) : null;
        $senderId = (int) $data['user_id'];
        // Un sí: el producto va a la lista de compras de quien lo mandó (si ya estaba, queda una vez).
        $added = false;
        if ($product && in_array($reaction, self::POSITIVE, true)) {
            try {
                $lists = app(ShoppingListService::class);
                $lists->add($user, $lists->defaultList(User::findOrFail($senderId)), $product->id);
                $added = true;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                // La lista está llena: la respuesta llega igual.
            }
        }
        $body = $product ? 'Sobre '.$product->name.($added ? '. Lo sumamos a tu lista de compras.' : '.') : '';
        $this->notifications->send($senderId, 'look_reaction', "{$user->name}: ".self::REACTIONS[$reaction], $body, [
            'user_id' => $user->id,
            'reaction' => $reaction,
            'added_to_list' => $added,
        ], $product?->id);

        return $notification;
    }

    /**
     * "Voy al súper": a las cuentas del Hogar.
     *
     * @return int a cuántas les llegó
     */
    public function atStore(User $user): int
    {
        $recent = Notification::where('kind', 'at_store')->where('data->user_id', $user->id)
            ->where('date', '>', now()->subMinutes(self::AT_STORE_COOLDOWN_MINUTES))->exists();
        if ($recent) {
            throw ValidationException::withMessages(['at_store' => 'Ya le avisaste a tu Hogar hace un rato.']);
        }
        $ids = $this->homeAccountIds($user);
        if (! $ids) {
            throw ValidationException::withMessages(['at_store' => 'No hay personas con cuenta en tu Hogar.']);
        }
        $this->notifications->send($ids, 'at_store', "{$user->name} va al súper", '¿Te falta algo? Sumalo a tu lista de compras: la va a ver.', ['user_id' => $user->id]);

        return count($ids);
    }

    /**
     * Las cuentas de las personas que esta cuenta tiene agregadas (vinculadas).
     *
     * @return array<int, int>
     */
    public function contactIds(User $user): array
    {
        return $user->visibleProfiles()
            ->where('profiles.is_main', true)
            ->where('profiles.owner_id', '!=', $user->id)
            ->pluck('profiles.owner_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return array<int, int> */
    private function homeAccountIds(User $user): array
    {
        $homeId = Group::where('owner_id', $user->id)->where('kind', Group::HOME)->value('id');
        if (! $homeId) {
            return [];
        }

        return Profile::whereIn('id', DB::table('group_profile')->where('group_id', $homeId)->pluck('profile_id'))
            ->where('is_main', true)
            ->whereIn('owner_id', $this->contactIds($user))
            ->pluck('owner_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function money(float $price): string
    {
        $decimals = floor($price) == $price ? 0 : 2;

        return number_format($price, $decimals, ',', '.');
    }
}
