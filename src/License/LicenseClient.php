<?php

declare(strict_types=1);

namespace Tallyst\XfRedirect\License;

use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;

/**
 * LicenseClient — domain-bound license check ("phone-home").
 *
 * Model: the buyer registers the domain their Flarum runs on at purchase time.
 * On its own host this extension asks the license server "is <host> licensed?",
 * caches the answer in settings, and re-checks periodically. NO license code to
 * paste — the domain IS the key.
 *
 * Cadence: cached (TTL_OK, 24h) so normal traffic NEVER hits the network — it
 * just reads the setting. A stale cache (or a changed host) triggers one fresh
 * check. See LicenseCheckCommand for the scheduled (cron) refresh.
 *
 * SIGNED: a definitive answer must carry a valid Ed25519 signature over
 * (nonce + domain + product + licensed), verified with LICENSE_PUBLIC_KEY. This
 * stops a MITM / fake endpoint forging licensed:true, and the domain binding
 * stops replaying a genuine "true" onto another domain. An unsigned / invalid /
 * unreachable response is NOT definitive → fail-open (below).
 *
 * FAIL-OPEN: only a VALID signed licensed:false ('inactive') disables the
 * extension. Unknown / unreachable / unverifiable stays active (+ admin notice),
 * so OUR downtime never breaks the customer's forum. (Trade-off: a non-buyer who
 * firewalls our server stays on 'unverified' = active — acceptable, this is an
 * honest-customer gate, and the extension is only useful on the real domain.)
 */
final class LicenseClient
{
    public const PREFIX = 'tallyst-xf-redirect.';

    private const PRODUCT      = 'xf-redirect';
    private const ENDPOINT     = 'https://license.tallyst.dev/v1/check';
    private const TTL_OK       = 86400; // 24h — re-check a definitive answer daily
    private const TTL_RETRY    = 3600;  // 1h  — retry sooner while still unverified
    private const HTTP_TIMEOUT = 4.0;   // hard cap so a check never hangs a request

    /**
     * Ed25519 public key (base64) of the license server. Produced by
     * `php bin/license keygen` and pasted here before release. While empty, no
     * response can be verified → the extension always fails open (active).
     */
    private const LICENSE_PUBLIC_KEY = 'DvPxdIBu7lkZLuVlXfCkhod6AsRfMQ9M9SJ0xb9mw8Y=';

    private ?bool $memo = null;

    public function __construct(
        private SettingsRepositoryInterface $settings,
        private Config $config
    ) {
    }

    /**
     * May the extension act on this request? Read by RedirectMiddleware.
     * True for 'active' AND 'unverified' (fail-open); false only for 'inactive'.
     */
    public function isActive(): bool
    {
        return $this->memo ??= ($this->status() !== 'inactive');
    }

    /**
     * Cached status for the admin UI and the gate.
     * 'active' | 'inactive' | 'unverified'. Refreshes lazily when stale.
     */
    public function status(): string
    {
        $host    = $this->siteHost();
        $status  = $this->get('license.status') ?: 'unverified';
        $domain  = $this->get('license.domain') ?: '';
        $checked = (int) $this->get('license.checked_at');

        $ttl   = in_array($status, ['active', 'inactive'], true) ? self::TTL_OK : self::TTL_RETRY;
        $fresh = $checked > 0 && ($this->now() - $checked) < $ttl && $domain === $host;

        return $fresh ? $status : $this->refresh($host);
    }

    /** Force a phone-home now; store + return the resulting status. */
    public function refresh(?string $host = null): string
    {
        $host     = $host ?? $this->siteHost();
        $previous = (string) ($this->get('license.status') ?: '');
        $nonce    = bin2hex(random_bytes(16));

        try {
            $res = (new Client())->get($this->endpoint(), [
                'query'       => ['domain' => $host, 'product' => self::PRODUCT, 'nonce' => $nonce],
                'timeout'     => self::HTTP_TIMEOUT,
                'http_errors' => false,
            ]);
            $body = json_decode((string) $res->getBody(), true);

            // Definitive only if signed & verified, bound to our nonce + domain.
            if ($res->getStatusCode() === 200
                && is_array($body)
                && array_key_exists('licensed', $body)
                && ($body['nonce'] ?? null) === $nonce
                && $this->verify(
                    $this->signedMessage($nonce, $host, (bool) $body['licensed']),
                    (string) ($body['signature'] ?? '')
                )
            ) {
                $status = $body['licensed'] ? 'active' : 'inactive';
                $this->store($status, $host);

                return $status;
            }
            throw new \RuntimeException('unsigned/unverifiable license response'); // not definitive -> fail-open
        } catch (\Throwable) {
            // FAIL-OPEN: ride the last known good; never hard-fail on our outage.
            $status = in_array($previous, ['active', 'inactive'], true) ? $previous : 'unverified';
            $this->store($status, $host);

            return $status;
        }
    }

    /** License server endpoint; overridable via setting (staging/self-host). */
    private function endpoint(): string
    {
        return $this->get('license.endpoint') ?: self::ENDPOINT;
    }

    /**
     * The domain the license is bound to = this Flarum's own (canonical) host,
     * normalized identically to the server (lowercase, no port, no leading www.)
     * so the signed message matches on both sides.
     */
    private function siteHost(): string
    {
        try {
            $host = strtolower((string) $this->config->url()->getHost());
            $host = preg_replace('/:\d+$/', '', $host) ?? $host;
            return preg_replace('/^www\./', '', $host) ?? $host;
        } catch (\Throwable) {
            return '';
        }
    }

    /** Canonical message the server signed; must byte-match Signer::message(). */
    private function signedMessage(string $nonce, string $domain, bool $licensed): string
    {
        return implode("\n", [
            'xfredirect-license:v1',
            $nonce,
            $domain,
            self::PRODUCT,
            $licensed ? '1' : '0',
        ]);
    }

    /** Verify an Ed25519 signature with the embedded public key. */
    private function verify(string $message, string $signatureB64): bool
    {
        if (self::LICENSE_PUBLIC_KEY === '' || !function_exists('sodium_crypto_sign_verify_detached')) {
            return false; // unconfigured / no libsodium -> not verifiable -> fail-open
        }
        $sig = base64_decode($signatureB64, true);
        $pub = base64_decode(self::LICENSE_PUBLIC_KEY, true);
        if ($sig === false || $pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($sig, $message, $pub);
        } catch (\Throwable) {
            return false;
        }
    }

    private function store(string $status, string $host): void
    {
        $this->settings->set(self::PREFIX . 'license.status', $status);
        $this->settings->set(self::PREFIX . 'license.domain', $host);
        $this->settings->set(self::PREFIX . 'license.checked_at', (string) $this->now());
        $this->memo = null;
    }

    private function get(string $key): ?string
    {
        $v = $this->settings->get(self::PREFIX . $key);

        return $v === null ? null : (string) $v;
    }

    private function now(): int
    {
        return time();
    }
}
