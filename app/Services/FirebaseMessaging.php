<?php

namespace App\Services;

use App\Exceptions\FirebaseMessagingException;
use App\Models\IntegrationSetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use JsonException;
use SensitiveParameter;

class FirebaseMessaging
{
    private const string TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const string SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** @return array{project_id:string,client_email:string,private_key:string} */
    public static function credentials(#[SensitiveParameter] string $json): array
    {
        try {
            $account = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new FirebaseMessagingException('invalid_credentials');
        }

        if (! is_array($account) || ($account['type'] ?? null) !== 'service_account'
            || ! is_string($account['project_id'] ?? null) || ! preg_match('/\A[a-z][a-z0-9-]{4,28}[a-z0-9]\z/', $account['project_id'])
            || ! is_string($account['client_email'] ?? null) || ! preg_match('/\A[\w.+-]+@[\w.-]+\.gserviceaccount\.com\z/', $account['client_email'])
            || ! is_string($account['private_key'] ?? null) || ! str_starts_with($account['private_key'], '-----BEGIN PRIVATE KEY-----')
        ) {
            throw new FirebaseMessagingException('invalid_credentials');
        }

        $privateKey = openssl_pkey_get_private($account['private_key']);
        $details = $privateKey === false ? false : openssl_pkey_get_details($privateKey);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) {
            throw new FirebaseMessagingException('invalid_credentials');
        }

        return ['project_id' => $account['project_id'], 'client_email' => $account['client_email'], 'private_key' => $account['private_key']];
    }

    public function check(IntegrationSetting $settings): void
    {
        $this->request($settings, [
            'topic' => 'travelgo_configuration_check',
            'data' => ['check' => 'true'],
        ], validateOnly: true);
    }

    public function send(#[SensitiveParameter] IntegrationSetting $settings, #[SensitiveParameter] string $token, array $content, string $id): void
    {
        $this->request($settings, [
            'token' => $token,
            'notification' => ['title' => mb_strcut($content['title'], 0, 480, 'UTF-8'), 'body' => mb_strcut($content['body'], 0, 1500, 'UTF-8')],
            'data' => ['id' => $id],
            'android' => ['notification' => ['tag' => $id]],
            'apns' => ['headers' => ['apns-collapse-id' => $id]],
        ]);
    }

    private function request(#[SensitiveParameter] IntegrationSetting $settings, #[SensitiveParameter] array $message, bool $validateOnly = false): void
    {
        try {
            $key = $settings->api_key;
            if ($key === null) {
                throw new FirebaseMessagingException('missing');
            }
            $account = self::credentials($key);
            $cacheKey = 'firebase-oauth:'.hash('sha256', (string) $settings->getRawOriginal('api_key'));
            $response = Http::asJson()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(7)
                ->withToken($this->accessToken($account, $cacheKey))
                ->post("https://fcm.googleapis.com/v1/projects/{$account['project_id']}/messages:send", [
                    'validate_only' => $validateOnly, 'message' => $message,
                ]);
        } catch (DecryptException) {
            throw new FirebaseMessagingException('invalid_credentials');
        } catch (ConnectionException) {
            throw new FirebaseMessagingException('unavailable', retryable: true);
        }

        if ($response->status() === 401) {
            Cache::forget($cacheKey);
        }
        if (! $response->successful() || (! $validateOnly && ! is_string($response->json('name')))) {
            $this->fail($response);
        }
    }

    private function accessToken(#[SensitiveParameter] array $account, string $cacheKey): string
    {
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return Crypt::decryptString($cached);
        }

        $issued = now()->timestamp;
        $claim = self::encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.self::encode([
            'iss' => $account['client_email'], 'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL, 'iat' => $issued, 'exp' => $issued + 3600,
        ]);
        if (! openssl_sign($claim, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new FirebaseMessagingException('invalid_credentials');
        }

        $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $claim.'.'.self::base64Url($signature),
        ]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            $this->fail($response, oauth: true);
        }

        $token = $response->json('access_token');
        Cache::put($cacheKey, Crypt::encryptString($token), max(1, min(3600, (int) $response->json('expires_in', 3600)) - 90));

        return $token;
    }

    private function fail(#[SensitiveParameter] Response $response, bool $oauth = false): never
    {
        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            $header = $response->header('Retry-After');
            $retryAfter = ctype_digit($header) ? (int) $header : (int) strtotime($header) - now()->timestamp;
            throw new FirebaseMessagingException('unavailable', retryable: true, retryAfter: max($response->status() === 429 ? 60 : 0, $retryAfter));
        }

        $details = $response->json('error.details', []);
        $code = collect(is_array($details) ? $details : [])->firstWhere('@type', 'type.googleapis.com/google.firebase.fcm.v1.FcmError')['errorCode'] ?? null;
        throw new FirebaseMessagingException(match (true) {
            $oauth => 'invalid_credentials',
            $code === 'UNREGISTERED' => 'unregistered',
            $code === 'THIRD_PARTY_AUTH_ERROR' => 'apple_credentials',
            $code === 'SENDER_ID_MISMATCH' => 'wrong_project',
            in_array($response->status(), [401, 403], true) => 'permission_denied',
            default => 'rejected',
        });
    }

    private static function encode(array $value): string
    {
        return self::base64Url(json_encode($value, JSON_THROW_ON_ERROR));
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
