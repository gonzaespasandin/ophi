<?php

namespace App\Services\GooglePlay;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Habla con la Android Publisher API con una cuenta de servicio de Google
 * Cloud (el JSON que se descarga al crearla, con acceso a la app en Play
 * Console). El token de acceso se firma acá con openssl y se cachea.
 */
class HttpGooglePlayClient implements GooglePlayClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/androidpublisher';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const API = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/';

    public function __construct(
        private readonly string $packageName,
        private readonly ?string $serviceAccountPath,
    ) {}

    public function subscription(string $purchaseToken): GooglePlaySubscription
    {
        $response = Http::withToken($this->accessToken())
            ->get(self::API.$this->packageName.'/purchases/subscriptionsv2/tokens/'.rawurlencode($purchaseToken));

        if (! $response->successful()) {
            throw new GooglePlayException('Google Play no reconoció la compra ('.$response->status().')');
        }

        return GooglePlaySubscription::fromApi($response->json());
    }

    public function acknowledge(string $productId, string $purchaseToken): void
    {
        $url = self::API.$this->packageName.'/purchases/subscriptions/'.rawurlencode($productId)
            .'/tokens/'.rawurlencode($purchaseToken).':acknowledge';

        $response = Http::withToken($this->accessToken())->post($url);

        if (! $response->successful()) {
            throw new GooglePlayException('No se pudo reconocer la compra ('.$response->status().')');
        }
    }

    public function defer(string $purchaseToken, int $days): CarbonImmutable
    {
        // Google pide el etag de la suscripción tal como está ahora.
        $current = $this->subscription($purchaseToken);
        $response = Http::withToken($this->accessToken())
            ->post(self::API.$this->packageName.'/purchases/subscriptionsv2/tokens/'.rawurlencode($purchaseToken).':defer', [
                'deferralContext' => ['etag' => $current->etag, 'deferDuration' => ($days * 86400).'s'],
            ]);

        $expiry = $response->json('itemExpiryTimeDetails.0.expiryTime');
        if (! $response->successful() || ! $expiry) {
            throw new GooglePlayException('No se pudo correr el cobro ('.$response->status().')');
        }

        return CarbonImmutable::parse($expiry);
    }

    private function accessToken(): string
    {
        return Cache::remember('google_play_access_token', now()->addMinutes(50), function () {
            $account = $this->serviceAccount();
            $now = time();
            $jwt = $this->sign(
                ['alg' => 'RS256', 'typ' => 'JWT'],
                [
                    'iss' => $account['client_email'],
                    'scope' => self::SCOPE,
                    'aud' => self::TOKEN_URL,
                    'iat' => $now,
                    'exp' => $now + 3600,
                ],
                $account['private_key'],
            );

            $response = Http::asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            if (! $response->successful() || ! $response->json('access_token')) {
                throw new GooglePlayException('Google no entregó el token de la cuenta de servicio');
            }

            return $response->json('access_token');
        });
    }

    private function serviceAccount(): array
    {
        if (! $this->serviceAccountPath || ! is_readable($this->serviceAccountPath)) {
            throw new GooglePlayException('Falta configurar GOOGLE_PLAY_SERVICE_ACCOUNT');
        }

        $account = json_decode((string) file_get_contents($this->serviceAccountPath), true);

        if (! is_array($account) || empty($account['client_email']) || empty($account['private_key'])) {
            throw new GooglePlayException('El JSON de la cuenta de servicio no es válido');
        }

        return $account;
    }

    private function sign(array $header, array $claims, string $privateKey): string
    {
        $encode = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');
        $unsigned = $encode($header).'.'.$encode($claims);

        if (! openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new GooglePlayException('No se pudo firmar el token de la cuenta de servicio');
        }

        return $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }
}
