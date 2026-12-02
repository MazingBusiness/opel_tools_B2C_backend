<?php

namespace App\Modules\Order\Services;

use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\ZohoPaymentToken;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ZohoPaymentService
{
    private const REFRESH_LOCK_KEY = 'zoho_payments.token_refresh';

    private const REFRESH_BUFFER_MINUTES = 5;

    private const MIN_TTL_SECONDS = 60;

    private const MAX_TTL_SECONDS = 3600;

    public function authUrl(string $state = 'b2c_payment_oauth'): string
    {
        $accountId = (string) config('zoho_payments.account_id');
        $query = http_build_query([
            'scope' => config('zoho_payments.scope'),
            'client_id' => config('zoho_payments.client_id'),
            'soid' => config('zoho_payments.soid_prefix').'.'.$accountId,
            'state' => $state,
            'response_type' => 'code',
            'redirect_uri' => config('zoho_payments.oauth_redirect_uri'),
            'access_type' => 'offline',
        ]);

        return rtrim((string) config('zoho_payments.accounts_base'), '/').'/oauth/v2/org/auth?'.$query;
    }

    /**
     * Exchange authorization code for tokens and persist.
     *
     * @return array{access_token: string, refresh_token?: string, expires_in?: int}
     */
    public function exchangeCode(string $code): array
    {
        $response = Http::asForm()->timeout(20)->post(
            rtrim((string) config('zoho_payments.accounts_base'), '/').'/oauth/v2/token',
            [
                'grant_type' => 'authorization_code',
                'client_id' => config('zoho_payments.client_id'),
                'client_secret' => config('zoho_payments.client_secret'),
                'redirect_uri' => config('zoho_payments.oauth_redirect_uri'),
                'code' => $code,
            ],
        );

        $data = $response->json() ?? [];
        if (! $response->successful() || empty($data['access_token'])) {
            Log::error('[ZohoPayment] OAuth code exchange failed', [
                'status' => $response->status(),
                'error' => $data['error'] ?? null,
            ]);
            throw new RuntimeException('Failed to exchange Zoho OAuth code.');
        }

        $this->storeToken($data);

        return $data;
    }

    /**
     * @return array{access_token: string}|array{auth_required: true, auth_url: string}
     */
    public function accessTokenOrAuth(bool $forceRefresh = false, ?string $staleAccessToken = null): array
    {
        $token = ZohoPaymentToken::query()->orderByDesc('id')->first();
        if (! $token || ! $token->refresh_token) {
            return [
                'auth_required' => true,
                'auth_url' => $this->authUrl(),
            ];
        }

        if (! $forceRefresh && ! $this->needsRefresh($token)) {
            return ['access_token' => $token->access_token];
        }

        return Cache::lock(self::REFRESH_LOCK_KEY, 25)->block(10, function () use ($forceRefresh, $staleAccessToken): array {
            $latest = ZohoPaymentToken::query()->orderByDesc('id')->first();
            if (! $latest || ! $latest->refresh_token) {
                return [
                    'auth_required' => true,
                    'auth_url' => $this->authUrl(),
                ];
            }

            if ($forceRefresh) {
                if (
                    $staleAccessToken !== null
                    && $latest->access_token !== $staleAccessToken
                    && ! $this->needsRefresh($latest)
                ) {
                    return ['access_token' => $latest->access_token];
                }
            } elseif (! $this->needsRefresh($latest)) {
                return ['access_token' => $latest->access_token];
            }

            $this->refresh($latest);
            $latest->refresh();

            return ['access_token' => $latest->access_token];
        });
    }

    public function refresh(ZohoPaymentToken $token): void
    {
        $response = Http::asForm()->timeout(20)->post(
            rtrim((string) config('zoho_payments.accounts_base'), '/').'/oauth/v2/token',
            [
                'grant_type' => 'refresh_token',
                'client_id' => config('zoho_payments.client_id'),
                'client_secret' => config('zoho_payments.client_secret'),
                'refresh_token' => $token->refresh_token,
            ],
        );

        $data = $response->json() ?? [];
        if (! $response->successful() || empty($data['access_token'])) {
            Log::error('[ZohoPayment] Refresh failed', [
                'status' => $response->status(),
                'error' => $data['error'] ?? null,
            ]);
            throw new RuntimeException('Failed to refresh Zoho Payment token.');
        }

        $token->update([
            'access_token' => $data['access_token'],
            'expires_at' => $this->resolveExpiresAt($data),
            'refresh_token' => ! empty($data['refresh_token']) ? $data['refresh_token'] : $token->refresh_token,
        ]);
    }

    /**
     * @param  array{email?: string|null, phone?: string|null}  $customer
     * @return array{url: string, payment_link_id: string, expires_at: string}
     */
    public function createPaymentLink(Order $order, array $customer = []): array
    {
        $tok = $this->accessTokenOrAuth();
        if (! empty($tok['auth_required'])) {
            throw new RuntimeException('Zoho Payments OAuth required. Visit: '.$tok['auth_url']);
        }

        $expiresAt = now()->addDay()->toDateString();
        $payload = [
            'amount' => (float) $order->grand_total,
            'currency' => $order->currency ?: 'INR',
            'email' => ($customer['email'] ?? null) ?: 'orders@opel.local',
            'phone' => $this->nationalPhone($customer['phone'] ?? $order->shipping_phone),
            'reference_id' => $order->number,
            'description' => 'OPEL order '.$order->number,
            'expires_at' => $expiresAt,
            'notify_user' => false,
        ];

        $returnUrl = (string) config('zoho_payments.return_url');
        if ($this->isPublicHttpsUrl($returnUrl)) {
            $payload['return_url'] = $returnUrl;
        }

        $accountId = config('zoho_payments.account_id');
        $url = rtrim((string) config('zoho_payments.api_base'), '/').'/paymentlinks?account_id='.$accountId;

        $response = $this->sendAuthorizedPost($url, $payload, $tok['access_token']);
        if ($this->isUnauthorizedResponse($response)) {
            $refreshed = $this->accessTokenOrAuth(true, $tok['access_token']);
            if (! empty($refreshed['auth_required'])) {
                throw new RuntimeException('Zoho Payments OAuth required. Visit: '.$refreshed['auth_url']);
            }
            $response = $this->sendAuthorizedPost($url, $payload, $refreshed['access_token']);
        }

        if ($response->failed()) {
            Log::error('[ZohoPayment] Create link failed', [
                'status' => $response->status(),
                'message' => $response->json('message'),
            ]);
            $message = $response->json('message');
            throw new RuntimeException(is_string($message) && $message !== ''
                ? $message
                : 'Failed to create Zoho payment link.');
        }

        $data = $response->json() ?? [];
        $pl = $data['payment_links'] ?? $data['payment_link'] ?? $data;
        $paymentUrl = (string) ($pl['url'] ?? '');
        $paymentLinkId = (string) ($pl['payment_link_id'] ?? '');

        if ($paymentUrl === '') {
            Log::error('[ZohoPayment] Link URL missing', ['data' => $data]);
            throw new RuntimeException('Zoho payment link URL missing.');
        }

        return [
            'url' => $paymentUrl,
            'payment_link_id' => $paymentLinkId,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Server-side status check for a payment link (authoritative).
     *
     * @return array{status: string, payment_id: string|null, raw: array<string, mixed>}|null
     */
    public function fetchPaymentLink(string $paymentLinkId): ?array
    {
        $tok = $this->accessTokenOrAuth();
        if (! empty($tok['auth_required'])) {
            return null;
        }

        $accountId = config('zoho_payments.account_id');
        $url = rtrim((string) config('zoho_payments.api_base'), '/')
            .'/paymentlinks/'.rawurlencode($paymentLinkId)
            .'?account_id='.$accountId;

        $response = $this->sendAuthorizedGet($url, $tok['access_token']);
        if ($this->isUnauthorizedResponse($response)) {
            $refreshed = $this->accessTokenOrAuth(true, $tok['access_token']);
            if (! empty($refreshed['auth_required'])) {
                return null;
            }
            $response = $this->sendAuthorizedGet($url, $refreshed['access_token']);
        }

        if ($response->failed()) {
            Log::warning('[ZohoPayment] fetchPaymentLink failed', [
                'payment_link_id' => $paymentLinkId,
                'status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            return null;
        }

        $data = $response->json() ?? [];
        $pl = $data['payment_links'] ?? $data['payment_link'] ?? $data;
        $status = strtolower((string) ($pl['status'] ?? $data['status'] ?? ''));
        $paymentId = isset($pl['payment_id']) ? (string) $pl['payment_id'] : null;

        return [
            'status' => $status,
            'payment_id' => $paymentId,
            'raw' => is_array($data) ? $data : [],
        ];
    }

    public function isPaidStatus(string $status): bool
    {
        return in_array(strtolower($status), ['paid', 'success', 'succeeded', 'completed'], true);
    }

    public function isFailedStatus(string $status): bool
    {
        return in_array(strtolower($status), ['failed', 'failure', 'cancelled', 'canceled', 'expired'], true);
    }

    private function needsRefresh(ZohoPaymentToken $token): bool
    {
        return blank($token->access_token)
            || ! $token->expires_at
            || now()->greaterThanOrEqualTo($token->expires_at->copy()->subMinutes(self::REFRESH_BUFFER_MINUTES));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveExpiresAt(array $data): Carbon
    {
        $raw = null;
        if (isset($data['expires_in_sec']) && is_numeric($data['expires_in_sec']) && (int) $data['expires_in_sec'] > 0) {
            $raw = (int) $data['expires_in_sec'];
        } elseif (isset($data['expires_in']) && is_numeric($data['expires_in']) && (int) $data['expires_in'] > 0) {
            $raw = (int) $data['expires_in'];
        }

        if ($raw === null) {
            $seconds = self::MAX_TTL_SECONDS;
        } elseif ($raw > 86400) {
            $seconds = intdiv($raw, 1000);
        } else {
            $seconds = $raw;
        }

        $seconds = max(self::MIN_TTL_SECONDS, min($seconds, self::MAX_TTL_SECONDS));

        return now()->addSeconds($seconds);
    }

    private function isUnauthorizedResponse(Response $response): bool
    {
        if ($response->status() === 401) {
            return true;
        }

        if (! in_array($response->status(), [400, 403], true)) {
            return false;
        }

        $message = strtolower((string) $response->json('message', ''));

        return str_contains($message, 'not an authorized user')
            || str_contains($message, 'invalid oauth token')
            || str_contains($message, 'invalid_oauth_token');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendAuthorizedPost(string $url, array $payload, string $accessToken): Response
    {
        return Http::withHeaders([
            'Authorization' => 'Zoho-oauthtoken '.$accessToken,
            'Content-Type' => 'application/json',
        ])->timeout(20)->post($url, $payload);
    }

    private function sendAuthorizedGet(string $url, string $accessToken): Response
    {
        return Http::withHeaders([
            'Authorization' => 'Zoho-oauthtoken '.$accessToken,
            'Content-Type' => 'application/json',
        ])->timeout(20)->get($url);
    }

    private function nationalPhone(mixed $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?: '';
        if (str_starts_with($digits, '91') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }

        return $digits !== '' ? $digits : null;
    }

    private function isPublicHttpsUrl(string $url): bool
    {
        if (! str_starts_with($url, 'https://')) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        return ! in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function storeToken(array $data): void
    {
        ZohoPaymentToken::query()->delete();
        ZohoPaymentToken::query()->create([
            'access_token' => $data['access_token'],
            'refresh_token' => $data['refresh_token'] ?? null,
            'expires_at' => $this->resolveExpiresAt($data),
        ]);
    }
}
