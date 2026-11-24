<?php

namespace App\Services\Push;

use App\Models\DeviceToken;
use App\Models\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Manda cada aviso de la campana a los teléfonos por Firebase Cloud Messaging
 * (API HTTP v1), para que llegue con la app cerrada. Usa la cuenta de servicio
 * del proyecto de Firebase (el JSON de "Generar nueva clave privada"); sin
 * configurar no hace nada y la app sigue con su revisión periódica.
 */
class PushService
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    /** El canal de Android que crea la app ("Avisos"). */
    private const CHANNEL = 'avisos';

    public function __construct(private readonly ?string $credentialsPath) {}

    public function enabled(): bool
    {
        return $this->account() !== null;
    }

    /** @param array<int, int> $userIds */
    public function send(Notification $notification, array $userIds): void
    {
        $account = $this->account();
        if (! $account || ! $userIds) {
            return;
        }
        $tokens = DeviceToken::whereIn('user_id', $userIds)->pluck('token');
        if ($tokens->isEmpty()) {
            return;
        }

        try {
            $accessToken = $this->accessToken($account);
        } catch (\Throwable $e) {
            Log::warning('Push: no se pudo obtener el token de Firebase', ['error' => $e->getMessage()]);

            return;
        }

        $url = 'https://fcm.googleapis.com/v1/projects/'.$account['project_id'].'/messages:send';
        foreach ($tokens as $token) {
            $response = Http::withToken($accessToken)->timeout(10)->post($url, ['message' => $this->message($notification, $token)]);
            if ($response->successful()) {
                continue;
            }
            // El teléfono desinstaló la app o cerró sesión: el token ya no sirve.
            $code = $response->json('error.details.0.errorCode') ?? $response->json('error.status');
            if ($response->status() === 404 || in_array($code, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
                DeviceToken::where('token', $token)->delete();
            } else {
                Log::warning('Push: Firebase rechazó el envío', ['status' => $response->status(), 'code' => $code]);
            }
        }
    }

    /** El mensaje: lo muestra Android aunque la app esté cerrada; los datos sirven para abrir la campana. */
    public function message(Notification $notification, string $token): array
    {
        return [
            'token' => $token,
            'notification' => ['title' => $notification->title, 'body' => $notification->body],
            'data' => ['notification_id' => (string) $notification->id, 'kind' => (string) $notification->kind],
            'android' => [
                'priority' => 'high',
                'notification' => [
                    'channel_id' => self::CHANNEL,
                    // Tocarlo abre la campana de la app (intent-filter de MainActivity).
                    'click_action' => 'com.ophi.app.action.NOTIFICATIONS',
                    // Un aviso reenviado reemplaza al anterior en vez de sumarse.
                    'tag' => 'ophi-'.$notification->id,
                ],
            ],
        ];
    }

    private function accessToken(array $account): string
    {
        return Cache::remember('fcm_access_token', now()->addMinutes(50), function () use ($account) {
            $now = time();
            $jwt = $this->sign(
                ['alg' => 'RS256', 'typ' => 'JWT'],
                ['iss' => $account['client_email'], 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600],
                $account['private_key'],
            );
            $response = Http::asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);
            if (! $response->successful() || ! $response->json('access_token')) {
                throw new \RuntimeException('Google no entregó el token ('.$response->status().')');
            }

            return $response->json('access_token');
        });
    }

    private function account(): ?array
    {
        if (! $this->credentialsPath || ! is_readable($this->credentialsPath)) {
            return null;
        }
        $account = json_decode((string) file_get_contents($this->credentialsPath), true);
        if (! is_array($account) || empty($account['client_email']) || empty($account['private_key']) || empty($account['project_id'])) {
            return null;
        }

        return $account;
    }

    private function sign(array $header, array $claims, string $privateKey): string
    {
        $encode = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');
        $unsigned = $encode($header).'.'.$encode($claims);
        if (! openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('No se pudo firmar el token de Firebase');
        }

        return $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }
}
