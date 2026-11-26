<?php

namespace App\Support;

/**
 * Los planes base del producto premium en Play Console: el mensual (sin id fijo),
 * el anual y los del plan hogar (mensual y anual, cuestan como dos cuentas).
 */
final class PlayPlans
{
    public static function isAnnual(?string $basePlanId): bool
    {
        return $basePlanId !== null && in_array($basePlanId, [
            config('services.google_play.annual_base_plan_id'),
            config('services.google_play.household_annual_base_plan_id'),
        ], true);
    }

    public static function isHousehold(?string $basePlanId): bool
    {
        return $basePlanId !== null && in_array($basePlanId, [
            config('services.google_play.household_base_plan_id'),
            config('services.google_play.household_annual_base_plan_id'),
        ], true);
    }
}
