<?php

namespace App\Services\GooglePlay;

use Carbon\CarbonImmutable;

/** Lo que Google Play dice de una suscripción (purchases.subscriptionsv2). */
final class GooglePlaySubscription
{
    public function __construct(
        public readonly string $state,
        public readonly ?string $productId,
        public readonly ?CarbonImmutable $expiresAt,
        public readonly ?string $obfuscatedAccountId,
        public readonly bool $acknowledged,
        public readonly ?string $offerId = null,
        /** @var array<int, string> */
        public readonly array $offerTags = [],
        /** El plan base de Play Console (mensual o anual). */
        public readonly ?string $basePlanId = null,
        /** Lo pide Google para correr el cobro. */
        public readonly ?string $etag = null,
    ) {}

    /** Se compró el plan base anual. */
    public function isAnnual(?string $annualBasePlanId): bool
    {
        return $annualBasePlanId !== null && $this->basePlanId === $annualBasePlanId;
    }

    /** Se compró con la oferta de prueba gratis (por su id o la etiqueta "trial"). */
    public function isTrial(?string $trialOfferId): bool
    {
        return ($trialOfferId !== null && $this->offerId === $trialOfferId) || in_array('trial', $this->offerTags, true);
    }

    /** Activa o en período de gracia: el usuario tiene derecho a premium. */
    public function grantsAccess(): bool
    {
        return in_array($this->state, [
            'SUBSCRIPTION_STATE_ACTIVE',
            'SUBSCRIPTION_STATE_IN_GRACE_PERIOD',
        ], true);
    }

    public static function fromApi(array $data): self
    {
        $line = collect($data['lineItems'] ?? [])->first() ?? [];

        return new self(
            state: $data['subscriptionState'] ?? 'SUBSCRIPTION_STATE_UNSPECIFIED',
            productId: $line['productId'] ?? null,
            expiresAt: isset($line['expiryTime']) ? CarbonImmutable::parse($line['expiryTime']) : null,
            obfuscatedAccountId: $data['externalAccountIdentifiers']['obfuscatedExternalAccountId'] ?? null,
            acknowledged: ($data['acknowledgementState'] ?? '') === 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
            offerId: $line['offerDetails']['offerId'] ?? null,
            offerTags: array_values($line['offerDetails']['offerTags'] ?? []),
            basePlanId: $line['offerDetails']['basePlanId'] ?? null,
            etag: $data['etag'] ?? null,
        );
    }
}
