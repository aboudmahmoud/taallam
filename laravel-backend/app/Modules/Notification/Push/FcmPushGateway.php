<?php

declare(strict_types=1);

namespace App\Modules\Notification\Push;

use App\Modules\Notification\Api\PushGateway;
use App\Modules\Notification\Api\PushMessage;
use App\Modules\Notification\Api\SendResult;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Firebase Cloud Messaging HTTP v1 (Kotlin `FcmPushGateway`). Authenticates with a service account (JSON key file
 * outside the repository, path from configuration): signs a JWT with the account's RSA key, exchanges it for an OAuth
 * access token at the account's token_uri and caches the token until shortly before it expires.
 */
final class FcmPushGateway implements PushGateway
{
    private readonly string $clientEmail;

    private readonly string $tokenUri;

    private readonly string $privateKey;

    /** @var array{0: string, 1: int}|null token and expiry (epoch seconds) */
    private ?array $accessToken = null;

    public function __construct(private readonly string $projectId, string $credentialsFile)
    {
        /** @var array{client_email?: string, token_uri?: string, private_key?: string} $account */
        $account = json_decode((string) file_get_contents($credentialsFile), true, flags: JSON_THROW_ON_ERROR);
        $this->clientEmail = $account['client_email'] ?? throw new RuntimeException('The FCM credentials have no client_email');
        $this->tokenUri = $account['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $this->privateKey = $account['private_key'] ?? throw new RuntimeException('The FCM credentials have no private_key');
    }

    public function send(PushMessage $message): SendResult
    {
        $body = ['message' => [
            'token' => $message->token,
            'notification' => ['title' => $message->title, 'body' => $message->body],
            'data' => (object) $message->data,
            'android' => ['priority' => $message->critical ? 'HIGH' : 'NORMAL'],
            'apns' => ['headers' => ['apns-priority' => $message->critical ? '10' : '5']],
        ]];
        $response = Http::timeout(15)->connectTimeout(10)->withToken($this->token())->asJson()
            ->post("https://fcm.googleapis.com/v1/projects/{$this->projectId}/messages:send", $body);
        $status = $response->status();

        return match (true) {
            $status === 200 => SendResult::sent('fcm', is_string($response->json('name')) ? $response->json('name') : null),
            // UNREGISTERED (404) and INVALID_ARGUMENT for a malformed token (400) never succeed later.
            $status === 404, $status === 400 && stripos($response->body(), 'registration token') !== false => SendResult::invalidDestination("fcm {$status}"),
            $status === 401 => $this->unauthorized(),
            default => SendResult::failed("fcm {$status}"),
        };
    }

    private function unauthorized(): SendResult
    {
        $this->accessToken = null;

        return SendResult::failed('fcm 401');
    }

    private function token(): string
    {
        $now = time();
        if ($this->accessToken !== null && $now < $this->accessToken[1] - 120) {
            return $this->accessToken[0];
        }
        $response = Http::timeout(15)->asForm()->post($this->tokenUri, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $this->assertion($now),
        ]);
        if ($response->status() !== 200 || ! is_string($response->json('access_token'))) {
            throw new RuntimeException("FCM token exchange failed with HTTP {$response->status()}");
        }
        $expires = $response->json('expires_in');
        $this->accessToken = [$response->json('access_token'), $now + (is_int($expires) ? $expires : 3600)];

        return $this->accessToken[0];
    }

    private function assertion(int $now): string
    {
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $header = $b64('{"alg":"RS256","typ":"JWT"}');
        $claims = $b64(json_encode([
            'iss' => $this->clientEmail, 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => $this->tokenUri,
            'iat' => $now, 'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (! openssl_sign("{$header}.{$claims}", $signature, $this->privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the FCM assertion');
        }

        return "{$header}.{$claims}.".$b64($signature);
    }
}
