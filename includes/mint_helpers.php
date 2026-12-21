<?php
/**
 * Mint Helper Functions
 *
 * Utilities for testing and interacting with Cashu mints.
 */

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/config.php';

/**
 * A mint this server must not take new payments with: it says its money is not real
 * (NUT-06 `demo`), or it only offers keysets v3, which the wallet library cannot use.
 * The message is written for the shop owner. Not an InvalidArgumentException on purpose:
 * Invoice::recordCheckoutFailure() passes those through as the shop's own mistake.
 */
class MintUnusableException extends \RuntimeException {
    public const DEMO = 'demo';
    public const KEYSET_V3 = 'keyset_v3';

    public function __construct(
        private string $reason,
        string $message,
        ?\Throwable $previous = null,
        private ?string $mintUrl = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** The mint this is about, when known. */
    public function getMintUrl(): ?string {
        return $this->mintUrl;
    }

    /** A copy that names the mint (as configured for the store). */
    public function withMintUrl(string $mintUrl): self {
        return new self($this->reason, $this->getMessage(), $this->getPrevious(), $mintUrl);
    }

    /** One of the class constants; also the dashboard's checkout-failure reason. */
    public function getReason(): string {
        return $this->reason;
    }
}

class MintHelpers {
    public const DEMO_MINT_MESSAGE = 'This mint is a test mint: it says itself that its money is not real. '
        . 'Customers could "pay" without paying anything, so CashuPayServer does not take payments with it. '
        . 'Choose another mint.';

    public const KEYSET_V3_MESSAGE = 'This mint only offers a newer key type (keysets v3) that CashuPayServer '
        . 'does not support yet. Choose another mint; a later update of CashuPayServer will support it.';

    /**
     * Why a loaded wallet's mint must not be used for NEW incoming payments, or null.
     *
     * Only new payments: ecash already held at such a mint stays visible and can still be
     * withdrawn or exported (callers of this are the paths that create invoices, payment
     * requests and accept tokens, never the paths that pay out). Mint info is fetched by
     * every loadMint(), so a mint that turns `demo` on later is refused from its next
     * invoice on.
     */
    public static function walletProblem(\Cashu\Wallet $wallet): ?MintUnusableException {
        if (!self::demoMintsAllowed() && $wallet->isDemo()) {
            return new MintUnusableException(MintUnusableException::DEMO, self::DEMO_MINT_MESSAGE, null, $wallet->getMintUrl());
        }
        try {
            $wallet->getActiveKeysetId();
        } catch (\Cashu\UnsupportedKeysetVersionException $e) {
            return new MintUnusableException(MintUnusableException::KEYSET_V3, self::KEYSET_V3_MESSAGE, $e, $wallet->getMintUrl());
        } catch (\Throwable $e) {
            // Any other keyset problem is reported where it was reported before.
        }
        return null;
    }

    /** walletProblem() as a guard. @throws MintUnusableException */
    public static function assertWalletAcceptsPayments(\Cashu\Wallet $wallet): void {
        $problem = self::walletProblem($wallet);
        if ($problem !== null) {
            throw $problem;
        }
    }

    /**
     * Configuration-time check of a mint and unit (setup, adding or switching a mint,
     * enabling a backup), so a mint that cannot be used is reported now rather than at
     * the first payment. Only the two conditions above are decided here; a mint that
     * cannot be reached is left to the caller's own connection check.
     *
     * @throws MintUnusableException
     */
    public static function assertMintUsable(string $mintUrl, string $unit): void {
        require_once __DIR__ . '/../cashu-wallet-php/CashuWallet.php';
        try {
            $wallet = new \Cashu\Wallet(rtrim($mintUrl, '/'), strtolower($unit));
            $wallet->loadMint();
        } catch (\Throwable $e) {
            error_log('CashuPayServer: mint usability check could not load ' . $mintUrl . ': ' . $e->getMessage());
            return;
        }
        self::assertWalletAcceptsPayments($wallet);
    }

    /**
     * NUT-06 `demo` check on a /v1/info answer the caller already has, for the unit-less
     * setup step. @throws MintUnusableException
     */
    public static function assertInfoNotDemo(mixed $info): void {
        require_once __DIR__ . '/../cashu-wallet-php/CashuWallet.php';
        if (!self::demoMintsAllowed() && \Cashu\Wallet::isDemoInfo($info)) {
            throw new MintUnusableException(MintUnusableException::DEMO, self::DEMO_MINT_MESSAGE);
        }
    }

    /**
     * Whether a unit from Wallet::getSupportedUnits() is offered only on keysets v3:
     * active keysets exist, but none this version can use.
     */
    public static function unitIsV3Only(array $unitInfo): bool {
        if ((int)($unitInfo['activeCount'] ?? 0) === 0
            || !array_key_exists('supportedActiveCount', $unitInfo)
            || (int)$unitInfo['supportedActiveCount'] !== 0) {
            return false;
        }
        // Only keysets v3 are the reason here; other unusable IDs are left to the later
        // checks, as before.
        foreach ($unitInfo['keysets'] ?? [] as $keyset) {
            if (($keyset['active'] ?? false) && \Cashu\Keyset::isV3Id($keyset['id'] ?? null)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether mints that call themselves demo mints (NUT-06 `demo: true`, a test network
     * or a simulated Lightning backend such as testnut's FakeWallet) may take payments.
     * Off by default: their ecash is not real money. For development and testing only,
     * through CASHUPAY_ALLOW_DEMO_MINTS in config.local.php or the allow_demo_mints
     * setting.
     */
    public static function demoMintsAllowed(): bool {
        if (defined('CASHUPAY_ALLOW_DEMO_MINTS') && CASHUPAY_ALLOW_DEMO_MINTS) {
            return true;
        }
        try {
            $flag = Config::get('allow_demo_mints');
        } catch (\Throwable $e) {
            return false;
        }
        return $flag === true || $flag === 1 || $flag === '1' || $flag === 'true';
    }

    /**
     * Check an operator-supplied mint URL before the server talks to it (SPB-SSRF-001).
     *
     * The server fetches whatever mint URL it is given, from setup and the dashboard.
     * Pointed at 127.0.0.1, a LAN router or a cloud metadata address, that turns the
     * "test this mint" button into a way to probe the server's private network and read
     * back error text from it. Mints live on the public internet, so a host that resolves
     * to a private or reserved address is refused unless the operator opted in with the
     * `allow_private_mints` setting (or CASHUPAY_ALLOW_PRIVATE_MINTS in
     * config.local.php), e.g. for a test mint on their own machine.
     *
     * @return string The canonical mint URL
     * @throws \InvalidArgumentException with a message fit to show the operator
     */
    public static function assertSafeMintUrl(string $mintUrl): string {
        require_once __DIR__ . '/../cashu-wallet-php/CashuWallet.php';

        try {
            $canonical = \Cashu\MintClient::canonicalizeMintUrl($mintUrl);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(
                'That does not look like a mint address. It should start with https:// (for example https://mint.example.com).'
            );
        }

        $target = Security::resolveTarget($canonical);
        if ($target === null) {
            throw new \InvalidArgumentException(
                'The mint\'s address could not be found. Check it for typos and try again.'
            );
        }

        if (!self::privateMintsAllowed()) {
            foreach ($target['ips'] as $ip) {
                if (!Security::isPublicIp($ip)) {
                    throw new \InvalidArgumentException(
                        'That address points to a private or local network, not a public mint. '
                        . 'Use a mint on the internet (its address usually starts with https://).'
                    );
                }
            }
        }

        if (!self::plainHttpAllowed($canonical, $target['ips'])) {
            throw new \InvalidArgumentException(self::HTTP_MINT_MESSAGE);
        }

        return $canonical;
    }

    public const HTTP_MINT_MESSAGE = 'This mint address starts with http://, so payments to it would travel unprotected. '
        . 'Use the https:// address of the mint.';

    /**
     * Whether a URL may be used over plain http.
     *
     * Ecash sent to or from a mint is a bearer secret: over http anyone on the path can
     * read and spend it. Plain http is only accepted for a mint on the operator's own
     * machine or network (every address private or loopback), and only when private
     * mints are allowed at all, e.g. a local test mint or a Docker/Umbrel service name.
     *
     * @param string[] $ips addresses the host resolved to
     */
    public static function plainHttpAllowed(string $url, array $ips): bool {
        if (strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'http') {
            return true;
        }
        if ($ips === [] || !self::privateMintsAllowed()) {
            return false;
        }
        foreach ($ips as $ip) {
            if (Security::isPublicIp($ip)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether a stored mint URL is a public mint reached over plain http, for the
     * dashboard warning. Does not resolve DNS for https URLs; for http ones a failed
     * lookup is not reported (the connection would be refused anyway).
     */
    public static function isPublicHttpMint(string $mintUrl): bool {
        if (strtolower((string)parse_url($mintUrl, PHP_URL_SCHEME)) !== 'http') {
            return false;
        }
        $target = Security::resolveTarget($mintUrl);
        if ($target === null) {
            return false;
        }
        return !self::plainHttpAllowed($mintUrl, $target['ips']);
    }

    /**
     * Address policy for the wallet library's own connections (Cashu\ConnectGuard).
     *
     * Every mint request is resolved and checked again at connect time and pinned to
     * the checked addresses: assertSafeMintUrl() vets a URL once, but mint URLs are
     * stored and used for months, and a mint's DNS can later answer 127.0.0.1 (OPUS N2).
     * The LNURL callback a Lightning-address server names is held to the public-address
     * rule with no opt-out (OPUS N1). .onion hosts are not special-cased: this server has
     * no Tor proxy, so exempting them only created an unvetted path (MINIMAX 4.26).
     *
     * @return string[] CURLOPT_RESOLVE entries
     * @throws \RuntimeException when the address must not be reached
     */
    public static function connectGuard(string $url, string $purpose): array {
        if ($purpose === 'lnurl') {
            $target = Security::resolvePublicTarget($url);
            if ($target === null) {
                throw new \RuntimeException('the payment server\'s address is private, local or could not be found');
            }
            return $target['resolve'];
        }
        $target = self::privateMintsAllowed()
            ? Security::resolveTarget($url)
            : Security::resolvePublicTarget($url);
        if ($target === null) {
            throw new \RuntimeException('the mint\'s address is private, local or could not be found');
        }
        // Mint URLs stored before the http rule existed are refused here too.
        if (!self::plainHttpAllowed($url, $target['ips'])) {
            throw new \RuntimeException(self::HTTP_MINT_MESSAGE);
        }
        return $target['resolve'];
    }

    private static function privateMintsAllowed(): bool {
        if (defined('CASHUPAY_ALLOW_PRIVATE_MINTS') && CASHUPAY_ALLOW_PRIVATE_MINTS) {
            return true;
        }
        try {
            $flag = Config::get('allow_private_mints');
        } catch (\Throwable $e) {
            return false;
        }
        return $flag === true || $flag === 1 || $flag === '1' || $flag === 'true';
    }

    /**
     * Test mint invoice expiry by creating a small test quote.
     *
     * Returns expiry in seconds, or error details.
     *
     * @param string $mintUrl The mint URL to test
     * @param string $unit The unit to use (e.g., 'sat', 'eur')
     * @return array Test results with expiry_seconds, warning flag, etc.
     */
    public static function testExpiry(string $mintUrl, string $unit): array {
        require_once __DIR__ . '/../cashu-wallet-php/CashuWallet.php';

        try {
            $mintUrl = self::assertSafeMintUrl($mintUrl);
        } catch (\InvalidArgumentException $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'warning' => false,
                'expiry_seconds' => null
            ];
        }

        try {
            // Get minimum amount from mint info (NUT-4)
            $client = new \Cashu\MintClient(rtrim($mintUrl, '/'));
            $info = $client->get('info');

            $minAmount = 1;
            foreach ($info['nuts']['4']['methods'] ?? [] as $method) {
                if (($method['unit'] ?? '') === $unit && ($method['method'] ?? '') === 'bolt11') {
                    $minAmount = max(1, (int)($method['min_amount'] ?? 1));
                    break;
                }
            }

            // Create test quote
            $wallet = new \Cashu\Wallet($mintUrl, $unit);
            $wallet->loadMint();
            $problem = self::walletProblem($wallet);
            if ($problem !== null) {
                return [
                    'success' => false,
                    'error' => $problem->getMessage(),
                    'reason' => $problem->getReason(),
                    'warning' => false,
                    'expiry_seconds' => null,
                ];
            }
            $quote = $wallet->requestMintQuote($minAmount);

            // Calculate expiry in seconds from now
            $expirySeconds = ($quote->expiry ?? (time() + 900)) - time();

            // Consider expiry < 5 minutes as potentially problematic
            $isWarning = $expirySeconds < 300;

            return [
                'success' => true,
                'expiry_seconds' => $expirySeconds,
                'warning' => $isWarning,
                'min_amount' => $minAmount,
                'message' => $isWarning
                    ? "Invoice expiry is only " . round($expirySeconds / 60, 1) . " minutes. This may cause payment issues for customers."
                    : null
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'warning' => false,
                'expiry_seconds' => null
            ];
        }
    }

    /**
     * Get human-readable expiry description.
     *
     * @param int $seconds Expiry in seconds
     * @return string Human-readable description
     */
    public static function formatExpiry(int $seconds): string {
        if ($seconds < 60) {
            return "{$seconds} seconds";
        } elseif ($seconds < 3600) {
            $mins = round($seconds / 60, 1);
            return "{$mins} minutes";
        } else {
            $hours = round($seconds / 3600, 1);
            return "{$hours} hours";
        }
    }
}
