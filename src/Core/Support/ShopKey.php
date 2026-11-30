<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaPayPalHl\Core\Support;

use ImperaPayPalHl\Core\ShopConnect\ConnectionString;
use ImperaPayPalHl\Core\ShopConnect\SecretBox;
use ImperaPayPalHl\Core\ShopConnect\Signature;
use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;

/**
 * This shop's key for its one proxy: the proxy domain, a key id and a secret,
 * all from the connection string issued for this shop on that proxy
 * (contract v1, 3.2). This gateway has one proxy, no rotating pool.
 *
 * Stored in the gateway settings row: proxy_domain, shop_key_id and
 * shop_key_secret_enc - the secret encrypted (ShopConnect\SecretBox), never
 * shown again once saved.
 *
 * Signature protocol v1 lives in Core\ShopConnect\Signature (a copy of
 * admin-p/packages/shop-connect), byte for byte as SignedRequest on the proxy.
 */
final class ShopKey
{
    /** Gateway code of the proxy (contract v1, 1): a connection string for another gateway is refused. */
    public const GATEWAY = 'paypal_redirect';

    /** Label of the at-rest encryption key of the secret. */
    public const SECRET_INFO = 'impera-gateway-paypal-headless/shop-key-secret-v1';

    private const REPLAY_PREFIX = 'impera_pph_rid_';

    private const DB_VERSION = '1.1.0';

    private const DB_VERSION_OPTION = '_impera_pph_db_version';

    public static function keyId(): string
    {
        return trim((string) (self::settings()['shop_key_id'] ?? ''));
    }

    public static function secret(): string
    {
        return SecretBox::decrypt((string) (self::settings()['shop_key_secret_enc'] ?? ''), self::SECRET_INFO);
    }

    public static function isConfigured(): bool
    {
        return preg_match(ConnectionString::KEY_ID_PATTERN, self::keyId()) === 1
            && strlen(self::secret()) >= ConnectionString::MIN_SECRET_LENGTH;
    }

    /**
     * POSTs $payload to the proxy, signed. $url is the full proxy URL in the
     * "/?rest_route=/namespace/v1/path" form every caller uses.
     */
    public static function post(string $url, array $payload, int $timeout = 45): array|WP_Error
    {
        if (!self::isConfigured()) {
            return new WP_Error('impera_no_shop_key', 'The shop key for the proxy is not configured: paste the connection string in the gateway settings.');
        }

        $body = (string) wp_json_encode($payload);

        return wp_remote_post($url, [
            'sslverify' => true,
            'timeout'   => $timeout,
            'headers'   => Signature::headers(self::keyId(), self::secret(), 'POST', Signature::routeOf($url), $body, self::pluginTag()),
            'body'      => $body,
        ]);
    }

    /**
     * Checks a push from the proxy: our own key id, a fresh timestamp, the
     * signature over the raw body, and a request id not seen before. Push
     * handlers are idempotent, so a transient is enough for the replay window.
     */
    public static function verify(WP_REST_Request $request): bool
    {
        if (!self::isConfigured()) {
            return false;
        }

        $headers = [];

        foreach (['X-Key-Id', 'X-Timestamp', 'X-Request-Id', 'X-Signature'] as $name) {
            $headers[$name] = (string) $request->get_header($name);
        }

        $keyId = Signature::verifyPush(
            $headers,
            $request->get_method(),
            $request->get_route(),
            (string) $request->get_body(),
            static fn (string $keyId): string => hash_equals(self::keyId(), $keyId) ? self::secret() : ''
        );

        return $keyId !== null && Signature::checkReplay(self::REPLAY_PREFIX, $keyId, trim($headers['X-Request-Id']));
    }

    /**
     * X-Impera-Plugin: "<plugin code>/<version>", for reference only (contract v1, 2.4).
     */
    public static function pluginTag(): string
    {
        return IMPERA_PPH_PLUGIN_NAME . '/' . IMPERA_PPH_PLUGIN_VERSION;
    }

    /**
     * Parses a connection string into $settings (the gateway settings row
     * being saved): proxy_domain, shop_key_id, shop_key_secret_enc.
     *
     * @throws InvalidArgumentException with ConnectionString's reason code
     */
    public static function applyConnection(array $settings, string $raw): array
    {
        $connection = ConnectionString::parse($raw, self::GATEWAY);

        $settings['proxy_domain']        = $connection->host;
        $settings['shop_key_id']         = $connection->keyId;
        $settings['shop_key_secret_enc'] = SecretBox::encrypt($connection->secret, self::SECRET_INFO);

        unset($settings['shop_key_secret']);

        return $settings;
    }

    /**
     * 1.1.0: the plain shop key of the settings (a wp-config key wins, as it
     * used to) is stored encrypted, and the plain secret leaves the settings.
     * Runs on every request (plugins_loaded), works once.
     */
    public static function maybeUpgrade(): void
    {
        if (get_option(self::DB_VERSION_OPTION) === self::DB_VERSION) {
            return;
        }

        $settings = self::settings();
        $keyId    = self::legacyValue('IMPERA_PPH_KEY_ID', $settings['shop_key_id'] ?? '');
        $secret   = self::legacyValue('IMPERA_PPH_SECRET', $settings['shop_key_secret'] ?? '');

        if ($secret !== '' && ($settings['shop_key_secret_enc'] ?? '') === '') {
            $settings['shop_key_id']         = $keyId;
            $settings['shop_key_secret_enc'] = SecretBox::encrypt($secret, self::SECRET_INFO);
        }

        if (array_key_exists('shop_key_secret', $settings) || $secret !== '') {
            unset($settings['shop_key_secret']);
            update_option(self::settingsOption(), $settings);
        }

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    private static function legacyValue(string $constant, mixed $fromSettings): string
    {
        if (defined($constant) && trim((string) constant($constant)) !== '') {
            return trim((string) constant($constant));
        }

        return trim(is_scalar($fromSettings) ? (string) $fromSettings : '');
    }

    private static function settingsOption(): string
    {
        return 'woocommerce_' . IMPERA_PPH_GATEWAY_ID . '_settings';
    }

    private static function settings(): array
    {
        $settings = get_option(self::settingsOption(), []);

        return is_array($settings) ? $settings : [];
    }
}
