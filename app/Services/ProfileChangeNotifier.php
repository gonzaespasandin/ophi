<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Cuando cambian las restricciones de un perfil que otras cuentas tienen
 * agregado (una cuenta vinculada o un perfil compartido), se les avisa: los
 * veredictos que ya vieron (favoritos, lista de compras) pueden haber dejado
 * de valer. Un guardado es un solo aviso, con todo lo que cambió.
 */
class ProfileChangeNotifier
{
    /** Las tres familias de restricciones del asistente, con el nombre que va en el aviso. */
    private const CATEGORIES = [
        'Alergias' => ['singular' => 'alergia', 'plural' => 'alergias'],
        'Intolerancias' => ['singular' => 'intolerancia', 'plural' => 'intolerancias'],
        'Dietas especiales' => ['singular' => 'dieta', 'plural' => 'dietas'],
    ];

    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * @param array<int, int> $before ids de las restricciones antes de guardar
     * @param array<int, string> $termsBefore lo que evitaba por nombre antes de guardar
     */
    public function changed(Profile $profile, User $editor, array $before, array $termsBefore): void
    {
        $after = $profile->ingredients()->pluck('ingredients.id')->map(fn ($id) => (int) $id)->all();
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        $termsAfter = array_values($profile->custom_terms ?? []);
        $termsAdded = array_values(array_udiff($termsAfter, $termsBefore, 'strcasecmp'));
        $termsRemoved = array_values(array_udiff($termsBefore, $termsAfter, 'strcasecmp'));
        if (! $added && ! $removed && ! $termsAdded && ! $termsRemoved) {
            return;
        }

        $recipients = $this->watchers($profile, $editor);
        if (! $recipients) {
            return;
        }

        $names = Ingredient::whereIn('id', array_merge($added, $removed))->pluck('name', 'id');
        $categories = $this->categoriesOf(array_merge($added, $removed));
        $name = $profile->name;

        $addedParts = $this->describe($added, $names, $categories, $termsAdded);
        $removedParts = $this->describe($removed, $names, $categories, $termsRemoved);

        if ($addedParts && ! $removedParts) {
            $title = "{$name} agregó {$this->sentence($addedParts)}";
            $body = 'Revisá tus favoritos y tu lista: algún producto puede haber dejado de ser apto.';
        } elseif ($removedParts && ! $addedParts) {
            $title = "{$name} sacó {$this->sentence($removedParts, removing: true)}";
            $body = "Ahora puede haber más productos aptos para {$name}.";
        } else {
            $title = "{$name} cambió su perfil";
            $body = 'Agregó '.$this->sentence($addedParts).'. Sacó '.$this->sentence($removedParts, removing: true).'. Revisá tus favoritos y tu lista.';
        }

        $this->notifications->send($recipients, 'profile_changed', $title, $body, [
            'profile_id' => $profile->id,
            'profile_name' => $name,
            'added' => count($added) + count($termsAdded),
            'removed' => count($removed) + count($termsRemoved),
        ]);
    }

    /**
     * Quienes ven el perfil, menos quien lo editó: las cuentas con las que está compartido y,
     * si lo editó una de ellas, también la persona dueña.
     *
     * @return array<int, int>
     */
    private function watchers(Profile $profile, User $editor): array
    {
        $ids = DB::table('profile_user')->where('profile_id', $profile->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        if ($profile->owner_id) {
            $ids[] = (int) $profile->owner_id;
        }

        return array_values(array_diff(array_unique($ids), [(int) $editor->id]));
    }

    /**
     * Cada restricción con su familia (alergias, intolerancias o dietas), mirando hasta dos
     * niveles para arriba (las alergias van agrupadas: Alergias → Frutas → Cítricos).
     *
     * @param array<int, int> $ids
     * @return array<int, string|null> id => familia
     */
    private function categoriesOf(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $roots = Ingredient::whereIn('name', array_keys(self::CATEGORIES))->pluck('name', 'id');
        $parents = DB::table('ingredient_ingredient')->whereIn('child_id', $ids)->get(['child_id', 'parent_id']);
        $grandParents = DB::table('ingredient_ingredient')->whereIn('child_id', $parents->pluck('parent_id'))->get(['child_id', 'parent_id']);

        $result = [];
        foreach ($ids as $id) {
            $result[$id] = null;
            foreach ($parents->where('child_id', $id) as $parent) {
                if (isset($roots[$parent->parent_id])) {
                    $result[$id] = $roots[$parent->parent_id];
                    break;
                }
                foreach ($grandParents->where('child_id', $parent->parent_id) as $grand) {
                    if (isset($roots[$grand->parent_id])) {
                        $result[$id] = $roots[$grand->parent_id];
                        break 2;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Agrupado por familia: [["Maní y Nuez", "alergias"], ["Gluten", "intolerancias"], ...].
     *
     * @return array<int, array{0: string, 1: string, 2: int}>
     */
    private function describe(array $ids, $names, array $categories, array $terms): array
    {
        $groups = [];
        foreach ($ids as $id) {
            $groups[$categories[$id] ?? 'otras'][] = $names[$id] ?? 'una restricción';
        }
        $parts = [];
        foreach ($groups as $category => $items) {
            $label = self::CATEGORIES[$category] ?? ['singular' => 'restricción', 'plural' => 'restricciones'];
            $parts[] = [$this->join($items), count($items) === 1 ? $label['singular'] : $label['plural'], count($items)];
        }
        if ($terms) {
            $quoted = array_map(fn ($term) => "«{$term}»", $terms);
            $parts[] = [$this->join($quoted), 'lo que evita', count($terms)];
        }

        return $parts;
    }

    /** "Maní a sus alergias y Gluten a sus intolerancias" (o "de sus" al sacar). */
    private function sentence(array $parts, bool $removing = false): string
    {
        $preposition = $removing ? 'de' : 'a';
        $pieces = array_map(function (array $part) use ($preposition) {
            [$items, $label] = $part;
            if ($label === 'lo que evita') {
                return "{$items} ".($preposition === 'a' ? 'a lo que evita' : 'de lo que evita');
            }
            // "a sus alergias" aunque sea una sola: así lo dice la gente ("agregó Maní a sus alergias").
            $plural = str_ends_with($label, 's') ? $label : ($label === 'restricción' ? 'restricciones' : $label.'s');

            return "{$items} {$preposition} sus {$plural}";
        }, $parts);

        return $this->join($pieces);
    }

    private function join(array $items): string
    {
        if (count($items) <= 1) {
            return (string) ($items[0] ?? '');
        }
        $last = array_pop($items);

        return implode(', ', $items).' y '.$last;
    }
}
