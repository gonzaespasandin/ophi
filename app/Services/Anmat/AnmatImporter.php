<?php

namespace App\Services\Anmat;

use App\Models\AnmatGlutenFreeProduct;
use App\Models\AnmatRecall;
use App\Models\Notification;
use App\Models\Product;
use App\Support\Rnpa;
use Illuminate\Support\Facades\DB;

/** Trae a la base los datos de ANMAT y avisa de los retiros nuevos. */
class AnmatImporter
{
    public function __construct(
        private AnmatClient $client,
        private GlutenFreeListingParser $glutenFreeParser,
        private RecallsPageParser $recallsParser,
    ) {}

    /** @return array{rows: int, current: int} */
    public function importGlutenFree(?string $xlsx = null): array
    {
        $xlsx ??= $this->client->glutenFreeListing();
        $now = now();
        $rows = 0;
        $current = 0;
        $batch = [];

        foreach ($this->glutenFreeParser->parse($xlsx) as $row) {
            $key = Rnpa::key($row['rnpa']);
            if ($key === null) {
                continue;
            }
            $rows++;
            $current += mb_strtoupper($row['status']) === 'VIGENTE' ? 1 : 0;
            $batch[] = [...$row, 'rnpa_key' => $key, 'seen_at' => $now, 'created_at' => $now, 'updated_at' => $now];
            if (count($batch) === 500) {
                $this->upsertGlutenFree($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->upsertGlutenFree($batch);
        }

        // Lo que ya no está en el listado deja de valer: se borra.
        if ($rows > 0) {
            AnmatGlutenFreeProduct::where('seen_at', '<', $now)->delete();
        }

        return ['rows' => $rows, 'current' => $current];
    }

    /** @return array{recalls: int, new_active: int, notified_users: int} */
    public function importRecalls(?string $html = null): array
    {
        $html ??= $this->client->recallsPage();
        $newActive = 0;
        $notified = 0;

        foreach ($this->recallsParser->parse($html) as $row) {
            $recall = AnmatRecall::firstOrNew(['anmat_id' => $row['anmat_id']]);
            $wasActive = $recall->exists && $recall->isActive();
            $recall->fill($row)->save();

            $keys = collect($row['rnpas'])->map(fn ($rnpa) => Rnpa::key($rnpa))->filter()->unique()->values();
            DB::table('anmat_recall_rnpas')->where('anmat_recall_id', $recall->id)->delete();
            DB::table('anmat_recall_rnpas')->insert($keys->map(fn ($key) => ['anmat_recall_id' => $recall->id, 'rnpa_key' => $key])->all());

            if ($recall->isActive() && ! $wasActive) {
                $newActive++;
                $notified += $this->notifyScanners($recall, $keys->all());
            }
        }

        return ['recalls' => AnmatRecall::count(), 'new_active' => $newActive, 'notified_users' => $notified];
    }

    /**
     * Avisa a quienes escanearon alguno de los productos retirados. Devuelve a
     * cuántos usuarios se les avisó.
     */
    private function notifyScanners(AnmatRecall $recall, array $keys): int
    {
        if ($keys === []) {
            return 0;
        }
        $products = Product::query()->whereNotNull('rnpa')->get(['id', 'name', 'rnpa'])
            ->filter(fn ($product) => in_array(Rnpa::key($product->rnpa), $keys, true));
        $users = 0;

        foreach ($products as $product) {
            $userIds = DB::table('scans_history')->where('product_id', $product->id)->distinct()->pluck('user_id');
            if ($userIds->isEmpty()) {
                continue;
            }
            $notification = Notification::firstOrCreate(
                ['kind' => 'anmat_recall', 'product_id' => $product->id, 'anmat_recall_id' => $recall->id],
                [
                    'title' => "ANMAT retiró {$product->name}",
                    // Los lotes pueden ser largos: se ven completos en la ficha del producto.
                    'body' => $recall->reason ? 'Motivo: '.mb_strtolower($recall->reason).'.' : 'Revisá los lotes afectados en la ficha del producto.',
                    'date' => now(),
                ],
            );
            app(\App\Services\NotificationService::class)->deliver($notification, $userIds->all());
            $users += $userIds->count();
        }

        return $users;
    }

    private function upsertGlutenFree(array $batch): void
    {
        AnmatGlutenFreeProduct::upsert(
            $batch,
            ['anmat_id'],
            ['rnpa', 'rnpa_key', 'brand', 'fantasy_name', 'denomination', 'product_type', 'status', 'seen_at', 'updated_at'],
        );
    }
}
