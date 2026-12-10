<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class JwtService
{
    public function issueToken(User $user): string
    {
        $now = CarbonImmutable::now();
        $ttlMinutes = (int) config('hub.jwt.ttl_minutes');
        $refreshTtlMinutes = (int) config('hub.jwt.refresh_ttl_minutes');

        $payload = [
            'iss' => config('app.url'),
            'sub' => $user->id,
            'iat' => $now->timestamp,
            'exp' => $now->addMinutes($ttlMinutes)->timestamp,
            'nbf' => $now->timestamp,
            'jti' => bin2hex(random_bytes(16)),
            'r_exp' => $now->addMinutes($refreshTtlMinutes)->timestamp,
            'roles' => $user->getRoleNames()->values()->all(),
            'sv' => (int) $user->session_version,
        ];

        return $this->encode($payload);
    }

    /** Durée de vie d'un access token, en secondes (champ expires_in des réponses). */
    public function ttlSeconds(): int
    {
        return (int) config('hub.jwt.ttl_minutes') * 60;
    }

    public function decode(string $token, bool $allowExpired = false): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$header, $payload, $signature] = $parts;
        $validSignature = $this->base64UrlEncode(hash_hmac('sha256', $header.'.'.$payload, $this->secret(), true));
        if (! hash_equals($validSignature, $signature)) {
            return null;
        }

        $decoded = json_decode($this->base64UrlDecode($payload), true);
        if (! is_array($decoded)) {
            return null;
        }

        $now = CarbonImmutable::now()->timestamp;
        if (($decoded['nbf'] ?? 0) > $now) {
            return null;
        }

        if (! $allowExpired && ($decoded['exp'] ?? 0) < $now) {
            return null;
        }

        return $decoded;
    }

    /** Vrai si les sessions du compte ont été coupées depuis l'émission du token (claim sv périmé). */
    public function isRevokedSession(array $payload, User $user): bool
    {
        return (int) ($payload['sv'] ?? 0) !== (int) $user->session_version;
    }

    public function isBlacklisted(string $jti): bool
    {
        return DB::table('jwt_blacklisted_tokens')->where('jti', $jti)->exists();
    }

    public function blacklist(string $jti, int $expiresAt): void
    {
        DB::table('jwt_blacklisted_tokens')->updateOrInsert(
            ['jti' => $jti],
            ['expires_at' => CarbonImmutable::createFromTimestamp($expiresAt), 'created_at' => now(), 'updated_at' => now()]
        );
    }

    private function encode(array $payload): string
    {
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $encodedHeader = $this->base64UrlEncode(json_encode($header, JSON_UNESCAPED_SLASHES));
        $encodedPayload = $this->base64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $encodedHeader.'.'.$encodedPayload, $this->secret(), true));

        return $encodedHeader.'.'.$encodedPayload.'.'.$signature;
    }

    private function secret(): string
    {
        $secret = (string) config('hub.jwt.secret');

        // Sans secret, n'importe qui pourrait signer un token valide : on s'arrête net.
        if ($secret === '') {
            throw new \RuntimeException('JWT_SECRET (ou APP_KEY) manquant.');
        }

        return $secret;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($data, '-_', '+/'));
    }
}
