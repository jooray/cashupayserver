<?php
/**
 * CashuPayServer - Admin Interface
 *
 * Modern PWA admin dashboard with PIN access.
 */

// First, before any code that needs a newer PHP: explain startup problems plainly (A1).
require_once __DIR__ . '/includes/preflight.php';
require_once __DIR__ . '/includes/entrypoint_guard.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/invoice.php';
require_once __DIR__ . '/includes/lightning_address.php';
require_once __DIR__ . '/includes/transfer.php';
require_once __DIR__ . '/includes/locks.php';
require_once __DIR__ . '/includes/store_safety.php';
require_once __DIR__ . '/includes/recovery_kit.php';
require_once __DIR__ . '/includes/alerts.php';
require_once __DIR__ . '/includes/mint_helpers.php';
require_once __DIR__ . '/includes/background.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/urls.php';
require_once __DIR__ . '/includes/health.php';

/** Shown while a mint account is still being checked for this seed's earlier payments. */
const RECOVERY_IN_PROGRESS_MESSAGE = 'Saved. This server is now checking the mint for payments this '
    . 'store\'s recovery phrase received there before, so nothing is missed or reused. That finishes '
    . 'in the background, usually within a few minutes; until then new payments use another of your '
    . 'mints if one is ready.';
require_once __DIR__ . '/includes/update_check.php';

use Cashu\ProofState;

/**
 * Strip secrets from a store row before it is sent to the browser.
 *
 * seed_phrase and internal_api_key are wallet-controlling secrets and must never
 * leave the server. Any XSS in the admin SPA would otherwise be able to exfiltrate
 * them. See FABLE-SECURITY-AUDIT (HIGH-1).
 */
function cashupay_public_store(array $store): array {
    unset($store['seed_phrase'], $store['internal_api_key'], $store['internalApiKey']);
    if (array_key_exists('mint_unit', $store)) {
        $store['mint_unit'] = cashupay_display_unit($store['mint_unit']);
    }
    return $store;
}

/**
 * A unit as the dashboard may show it. The unit is whatever a mint advertised, and
 * older installs stored it unchecked; one carrying markup ran script in the operator's
 * session. Anything but plain letters and digits is shown as "unknown".
 */
function cashupay_display_unit(?string $unit): string {
    $unit = strtolower(trim((string)$unit));
    return preg_match('/^[a-z0-9]{1,16}$/', $unit) ? $unit : 'unknown';
}

/**
 * Price an amount typed into the dashboard's "Request" modal in the store's mint unit.
 *
 * The one place that decides what a request costs, used by both the live preview and
 * invoice creation, so the browser never supplies a converted amount: it sends what
 * the operator typed and the currency, and the server converts with the same function
 * and the same rate rules invoice pricing uses (ExchangeRates::convertToMintUnit(),
 * rounded up, the store's conversion fee and price providers).
 *
 * Accepted currencies: the store's mint unit, sat, and the dashboard's fiat whitelist.
 *
 * @throws InvalidArgumentException Input the operator should correct
 * @throws Exception No usable exchange rate (ExchangeRates::UNAVAILABLE_MESSAGE)
 * @return array{amount: string, currency: string, mintUnit: string, amountInMintUnit: int,
 *               converted: bool, feePercent: float, rates: list<array>}
 */
function cashupay_price_request(array $store, mixed $amountRaw, mixed $currencyRaw): array {
    require_once __DIR__ . '/includes/rates.php';
    if (!is_string($amountRaw) || !is_string($currencyRaw)) {
        throw new InvalidArgumentException('Invalid amount');
    }
    $mintUnit = strtolower((string)($store['mint_unit'] ?? 'sat'));
    $code = strtolower(trim($currencyRaw));
    if ($code === 'sats') {
        $code = 'sat';
    }
    if ($code === '') {
        $code = $mintUnit;
    }
    if ($code === $mintUnit || $code === 'sat') {
        $currency = strtoupper($code);
    } elseif (($fiat = ExchangeRates::dashboardFiat($code)) !== null) {
        $currency = $fiat;
    } else {
        throw new InvalidArgumentException('Payment requests cannot be made in that currency.');
    }

    $amountRaw = trim($amountRaw);
    if (!preg_match('/^\d{1,15}(\.\d{1,8})?$/', $amountRaw)) {
        throw new InvalidArgumentException('Enter the amount as a plain number, like 12.50.');
    }
    $amount = ExchangeRates::normalizeDecimal($amountRaw);
    if ($amount === '0') {
        throw new InvalidArgumentException('Enter an amount above zero.');
    }
    // More decimals than the currency has would be rounded up silently; say so instead.
    $decimals = Config::unitDecimals($currency);
    $point = strpos($amount, '.');
    if ($point !== false && strlen($amount) - $point - 1 > $decimals) {
        throw new InvalidArgumentException($decimals === 0
            ? "{$currency} amounts are whole numbers."
            : "{$currency} amounts have at most {$decimals} decimals.");
    }

    $fee = (float)($store['exchange_fee_percent'] ?? 0);
    $primary = $store['price_provider_primary'] ?? 'coingecko';
    $secondary = $store['price_provider_secondary'] ?? 'binance';
    // Throws when no rate two sources agree on is at hand: no preview, no invoice.
    $inMintUnit = ExchangeRates::convertToMintUnit($amount, $currency, $mintUnit, $fee, $primary, $secondary);
    if ($inMintUnit < 1) {
        throw new InvalidArgumentException('That amount is too small.');
    }

    $rates = [];
    foreach (array_unique([$currency, strtoupper($mintUnit)]) as $cur) {
        if (in_array($cur, ['SAT', 'SATS', 'MSAT', 'BTC'], true)) {
            continue;
        }
        $quote = ExchangeRates::quote($cur, $primary, $secondary);
        if ($quote !== null) {
            $rates[] = ['currency' => $cur] + $quote;
        }
    }
    $converted = $currency !== strtoupper($mintUnit);
    return [
        'amount' => $amount,
        'currency' => $currency,
        'mintUnit' => cashupay_display_unit($mintUnit),
        'amountInMintUnit' => $inMintUnit,
        'converted' => $converted,
        'feePercent' => $converted ? max(0.0, min(100.0, $fee)) : 0.0,
        'rates' => $rates,
    ];
}

/**
 * Reasons a store is not safe to delete, in plain language.
 *
 * @return string[] Empty when nothing is outstanding
 */
/**
 * Settle the ledger row for a token we have just seen redeemed.
 *
 * The export screen watches the mint and turns green the moment the recipient cashes a
 * token in. That used to be all it did: the proofs were marked spent but the transfer
 * stayed pending, so closing the modal revealed a dashboard still calling the very token
 * the operator had just watched being claimed "not cashed in yet" — and it stayed that
 * way until the round-robin reconcile task came around, which can be minutes.
 *
 * Whoever observes the redemption is in the best position to record it, so record it here.
 */
/**
 * The wallet account a transfer row was paid from, as [mint_url, unit], nulls when the
 * row predates those columns (the library then finds the account holding the proofs).
 *
 * @return array{0: ?string, 1: ?string}
 */
function cashupay_transfer_account(array $row): array {
    $mint = trim((string)($row['mint_url'] ?? ''));
    $unit = strtolower(trim((string)($row['unit'] ?? '')));
    return [$mint !== '' ? $mint : null, $mint !== '' && $unit !== '' ? $unit : null];
}

function cashupay_settle_redeemed_transfer(string $storeId, array $secrets): void {
    try {
        $row = Transfer::findPendingBySecrets($storeId, $secrets);
        if ($row === null) {
            return;
        }
        Transfer::complete($row['id'], (int)$row['amount']);
    } catch (Throwable $e) {
        // The money is already settled at the mint; a bookkeeping failure must not turn
        // a successful redemption into an error on the operator's screen.
        error_log('CashuPayServer: could not settle redeemed transfer: ' . $e->getMessage());
    }
}


/**
 * Everything an operator needs to answer "why wasn't my order marked paid?".
 *
 * Background heartbeat, unresolved outgoing operations, stuck invoices and failed
 * webhook deliveries — the three things that are otherwise only visible in error_log.
 */
function cashupay_diagnostics(?string $storeId): array {
    require_once __DIR__ . '/includes/background_runner.php';

    $background = BackgroundRunner::status();
    $stale = $background['secondsAgo'] === null || $background['secondsAgo'] > 900;

    // Opportunistic background processing needs a trusted origin to call. Without a
    // configured base_url the trigger refuses to send the internal cron key to a host
    // derived from the request, so page traffic no longer starts background work at
    // all. An install upgraded from a version that had no such check would otherwise
    // just go quiet, with the generic "tasks haven't run" message as the only clue.
    $needsBaseUrl = !Urls::isWordPress() && !Config::get('base_url');

    // WordPress: the next WooCommerce step (install, activate, connect) that wp-admin
    // shows as a notice (wordpress/btcpay-dependency.php). The operator lands here after
    // setup, not in wp-admin, and an unconnected shop takes no payments (ARGON UX-05).
    // Respects the notice's "I don't use WooCommerce" dismissal.
    $woocommerceStep = null;
    if (Urls::isWordPress() && function_exists('cashupay_btcpay_notice_step')) {
        try {
            $step = cashupay_btcpay_notice_step();
            if ($step !== null) {
                $woocommerceStep = [
                    'text' => (($step['intro'] ?? true)
                        ? 'To take payments in your WooCommerce shop, CashuPay needs the free "BTCPay for WooCommerce" plugin. '
                        : '') . $step['why'],
                    'label' => $step['url'] !== null ? $step['label'] : null,
                    'url' => $step['url'],
                    'external' => (bool)$step['external'],
                ];
            }
        } catch (Throwable $e) {
            error_log('CashuPayServer: WooCommerce step check failed: ' . $e->getMessage());
        }
    }

    $pendingTransfers = array_values(array_filter(
        Transfer::getPending(20),
        fn($row) => $storeId === null || $row['store_id'] === $storeId
    ));

    // Anything that should have settled by now: stuck mid-mint, or unpaid-but-recent
    // with a poll that is failing. Carrying the mint's own last word turns "it isn't
    // working" into something an operator can act on or report.
    $stuckInvoices = Database::fetchAll(
        "SELECT id, status, created_at, quote_id, last_poll_state, last_poll_error
         FROM invoices
         WHERE ((status = 'Processing' AND created_at < ?)
                OR (status = 'New' AND last_poll_error IS NOT NULL))
         " . ($storeId ? "AND store_id = ?" : "") . "
         ORDER BY created_at ASC LIMIT 20",
        $storeId ? [time() - 3600, $storeId] : [time() - 3600]
    );

    // Accounts the last background run could not reach. A backup mint being down is not
    // an emergency, but a *primary* mint being down means payments stop — and until now
    // neither appeared anywhere the operator would look.
    $unreachableAccounts = [];
    $lastResult = BackgroundRunner::status()['lastResult'] ?? null;
    foreach (($lastResult['tasks']['recover_wallet_operations']['errors'] ?? []) as $label => $error) {
        $parts = explode('|', (string)$label);
        $mint = $parts[1] ?? $label;
        $isPrimary = false;
        foreach (Database::fetchAll('SELECT mint_url FROM stores WHERE mint_url IS NOT NULL') as $row) {
            if (rtrim((string)$row['mint_url'], '/') === rtrim($mint, '/')) {
                $isPrimary = true;
                break;
            }
        }
        // Several stores can share a mint; one line per mint is enough.
        $unreachableAccounts[rtrim($mint, '/')] = [
            'mint' => $mint,
            'primary' => $isPrimary,
            'error' => is_string($error) ? $error : null,
        ];
    }
    $unreachableAccounts = array_values($unreachableAccounts);

    // Accounts still scanning the seed's history at a mint (after a mint change, an
    // imported seed or a new backup mint). A primary one means new payments wait for it.
    $recoveringAccounts = [];
    foreach (Database::fetchAll(
        'SELECT id, mint_url, mint_unit, wallet_account_id FROM stores
         WHERE mint_url IS NOT NULL AND seed_phrase IS NOT NULL AND wallet_account_id IS NOT NULL'
        . ($storeId ? ' AND id = ?' : ''),
        $storeId ? [$storeId] : []
    ) as $row) {
        $accounts = [[$row['mint_url'], $row['mint_unit'] ?? 'sat', true]];
        foreach (Database::fetchAll('SELECT mint_url, unit FROM store_mints WHERE store_id = ? AND enabled = 1', [$row['id']]) as $b) {
            $accounts[] = [$b['mint_url'], $b['unit'] ?? 'sat', false];
        }
        foreach ($accounts as [$mint, $unit, $primary]) {
            try {
                $meta = Database::fetchOne(
                    'SELECT ready, restore_error, restore_updated_at FROM cashu_wallet_metadata WHERE wallet_id = ?',
                    [\Cashu\WalletStorage::deriveWalletId($mint, $unit, $row['wallet_account_id'])]
                );
            } catch (Throwable $e) {
                $meta = null;
            }
            if ($meta !== null && (int)$meta['ready'] !== 1) {
                $recoveringAccounts[] = [
                    'mint' => $mint,
                    'primary' => $primary,
                    'error' => $meta['restore_error'] ?: null,
                    'updatedAt' => $meta['restore_updated_at'] !== null ? (int)$meta['restore_updated_at'] : null,
                ];
            }
        }
    }

    // Old records a mint dropped while this store's history was being checked there:
    // whatever was left on them is gone. Stays until the operator dismisses it.
    try {
        $abandonedKeysets = Invoice::abandonedKeysetNotices($storeId);
    } catch (Throwable $e) {
        $abandonedKeysets = [];
    }

    // Mints skipped for new payments (test mint, keysets v3 only), even when another
    // mint took the payment. Stays until that mint takes payments again or "Got it".
    try {
        $skippedMints = Invoice::skippedMintNotices($storeId);
    } catch (Throwable $e) {
        $skippedMints = [];
    }

    $failedDeliveries = (int)(Database::fetchOne(
        "SELECT COUNT(*) AS cnt FROM webhook_deliveries
         WHERE delivered_at IS NULL AND attempts > 0 AND signing_secret IS NOT NULL"
    )['cnt'] ?? 0);

    $pendingJournals = [];
    if ($storeId && Config::isStoreConfigured($storeId)) {
        try {
            $wallet = Invoice::getWalletInstance($storeId);
            foreach ($wallet->getStorage()->getPendingOperations() as $op) {
                $pendingJournals[] = [
                    'id' => $op['id'],
                    'type' => $op['type'],
                    'createdAt' => (int)$op['created_at'],
                    'ageSeconds' => time() - (int)$op['created_at'],
                ];
            }
        } catch (Throwable $e) {
            // Diagnostics must never be the thing that breaks the dashboard.
            $pendingJournals = [];
        }
    }

    // A public mint stored as http:// (accepted by older versions) is now refused at
    // connect time, so payments through it stop until the operator switches to https.
    $insecureMints = [];
    foreach (Database::fetchAll(
        "SELECT id, name, mint_url FROM stores WHERE mint_url LIKE 'http:%'" . ($storeId ? ' AND id = ?' : ''),
        $storeId ? [$storeId] : []
    ) as $row) {
        if (MintHelpers::isPublicHttpMint((string)$row['mint_url'])) {
            $insecureMints[] = ['store' => $row['name'], 'mint' => $row['mint_url'], 'primary' => true];
        }
    }
    foreach (Database::fetchAll(
        "SELECT s.name, m.mint_url FROM store_mints m JOIN stores s ON s.id = m.store_id
         WHERE m.mint_url LIKE 'http:%'" . ($storeId ? ' AND m.store_id = ?' : ''),
        $storeId ? [$storeId] : []
    ) as $row) {
        if (MintHelpers::isPublicHttpMint((string)$row['mint_url'])) {
            $insecureMints[] = ['store' => $row['name'], 'mint' => $row['mint_url'], 'primary' => false];
        }
    }

    $exposureWarning = cashupay_data_exposure_warning();

    // Most operators never open Settings, where the version line lives. An important
    // or security release is announced on the dashboard as well; it never blocks
    // anything (only a signed emergency notice can stop an install).
    $update = UpdateCheck::status();
    $updatePrompt = null;
    if ($update['outdated'] && ($update['severity'] !== 'normal' || $update['unsupported'])) {
        $updatePrompt = [
            'latest' => $update['latest'],
            'severity' => $update['unsupported'] ? 'security' : $update['severity'],
            'notes' => $update['notes'],
            'howTo' => Urls::isWordPress()
                ? 'Upgrading takes a few minutes: download a database backup under Settings, then '
                  . 'upload the new plugin zip in WordPress (Plugins → Add New → Upload Plugin) '
                  . 'and choose "Replace current with uploaded". Your payments and settings are kept.'
                : 'Upgrading takes a few minutes: download a database backup under Settings, then '
                  . 'unpack the new zip directly into the folder "' . basename(__DIR__) . '" with your '
                  . 'file manager or FTP program, replacing the old files (the zip has no folder of its '
                  . 'own). Leave the data folder exactly as it is. Then open this dashboard again.',
            'url' => ($update['url'] && cashupay_is_trusted_release_link($update['url']))
                ? $update['url'] : 'https://github.com/jooray/cashupayserver/releases',
        ];
    }

    // Money that stays at the payment service because no payout address is set (the
    // operator chose "Not now" in setup, or switched payouts off). Not an alarm: a
    // reminder with the amount, until a Lightning address is set (R2/A10, 2026-10-28).
    $payoutReminders = [];
    foreach (Database::fetchAll(
        "SELECT id, name, mint_unit FROM stores WHERE seed_phrase IS NOT NULL AND mint_url IS NOT NULL
         AND (auto_melt_enabled = 0 OR auto_melt_enabled IS NULL OR auto_melt_address IS NULL OR auto_melt_address = '')"
        . ($storeId ? ' AND id = ?' : ''),
        $storeId ? [$storeId] : []
    ) as $row) {
        try {
            $held = Invoice::getBalance($row['id']);
        } catch (Throwable $e) {
            continue;
        }
        if ($held > 0) {
            $payoutReminders[] = ['store' => $row['name'], 'amount' => $held, 'unit' => $row['mint_unit'] ?? 'sat'];
        }
    }

    // Customers who could not start a payment (A11): only the shop used to know.
    $checkoutFailures = [];
    foreach (Database::fetchAll(
        'SELECT id, name, mint_url FROM stores WHERE mint_url IS NOT NULL' . ($storeId ? ' AND id = ?' : ''),
        $storeId ? [$storeId] : []
    ) as $row) {
        $f = Config::get('checkout_failures_' . $row['id']);
        if (!is_array($f) || time() - (int)($f['last'] ?? 0) > 86400) {
            continue;
        }
        $checkoutFailures[] = [
            'store' => $row['name'],
            // The mint the failure belongs to; older records name none: the main mint.
            'mint' => is_string($f['mint_url'] ?? null) && $f['mint_url'] !== '' ? $f['mint_url'] : $row['mint_url'],
            'since' => (int)$f['first'],
            'last' => (int)$f['last'],
            'count' => (int)$f['count'],
            'reason' => (string)$f['reason'],
            'detail' => (string)($f['detail'] ?? ''),
            'recent' => time() - (int)$f['last'] < 7200,
        ];
    }

    // A recovery sheet for the current list of mints (R8). Not an alarm.
    $recoveryKitReminders = [];
    foreach (Database::fetchAll(
        "SELECT id, name FROM stores WHERE seed_phrase IS NOT NULL AND seed_phrase != ''"
        . ($storeId ? ' AND id = ?' : ''),
        $storeId ? [$storeId] : []
    ) as $row) {
        $why = RecoveryKit::reminder($row['id']);
        if ($why !== null) {
            $recoveryKitReminders[] = ['store' => $row['name'], 'reason' => $why];
        }
    }

    return [
        // Shown as a banner that stays until it is fixed: it means the money is exposed.
        'databaseExposure' => $exposureWarning,
        'payoutReminders' => $payoutReminders,
        'recoveryKitReminders' => $recoveryKitReminders,
        'checkoutFailures' => $checkoutFailures,
        'updatePrompt' => $updatePrompt,
        'background' => $background + ['stale' => $stale, 'needsBaseUrl' => $needsBaseUrl],
        'woocommerceStep' => $woocommerceStep,
        'suggestedBaseUrl' => $needsBaseUrl ? rtrim(Config::getBaseUrl(), '/') : null,
        'pendingTransfers' => array_map([Transfer::class, 'formatForApi'], $pendingTransfers),
        'stuckInvoices' => $stuckInvoices,
        'failedWebhookDeliveries' => $failedDeliveries,
        'pendingWalletOperations' => $pendingJournals,
        'unreachableAccounts' => $unreachableAccounts,
        'recoveringAccounts' => $recoveringAccounts,
        'abandonedKeysets' => $abandonedKeysets,
        'skippedMints' => $skippedMints,
        'insecureMints' => $insecureMints,
        // Shop notifications the shop never confirmed, for "Tell the shop again" (UX-A3).
        'undeliveredWebhooks' => (function () use ($storeId) {
            try {
                return WebhookSender::listUndelivered($storeId, 20);
            } catch (Throwable $e) {
                return [];
            }
        })(),
        // A missing server address only *breaks* something when nothing else is
        // driving background work. With a real cron job running every minute the
        // installation is healthy, and shouting "needs attention" at an operator
        // whose site is fine teaches them to ignore the card.
        // An exported token nobody has cashed in yet is normal, not a fault, so it does
        // not raise an alarm on its own — it is listed so the operator can act on it.
        'needsAttention' => $stale
            || $exposureWarning !== null
            || !empty($insecureMints)
            || !empty($abandonedKeysets)
            || !empty($skippedMints)
            || !empty(array_filter($checkoutFailures, fn($f) => $f['recent']))
            || ($updatePrompt !== null && $updatePrompt['severity'] === 'security')
            || !empty(array_filter($background['failing'] ?? [], fn($t) => !empty($t['paymentPath'])))
            || !empty(array_filter($unreachableAccounts, fn($a) => $a['primary']))
            || !empty(array_filter($recoveringAccounts, fn($a) => $a['primary'] || $a['error'] !== null))
            || $failedDeliveries > 0
            || !empty($stuckInvoices)
            || !empty(array_filter(
                $pendingTransfers,
                fn($row) => $row['type'] !== Transfer::TYPE_TOKEN_EXPORT
            )),
    ];
}

// Security headers (admin SPA needs Nostr relays + CDNs, so a tuned CSP is used).
Security::setSecurityHeaders(Security::adminCsp());
// Every response here is operator-only (balances, invoices, seed reveals, backups);
// no browser or proxy cache may keep a copy.
header('Cache-Control: no-store');

// Check setup
if (!Database::isInitialized() || !Config::isSetupComplete()) {
    header('Location: ' . Urls::setup());
    exit;
}

// C1: Trigger background sync if needed (logged in users only)
// NOTE: Auto-melt is handled exclusively by cron.php via Background::trigger()
// to prevent race conditions from concurrent melt attempts
Auth::initSession();
if (Auth::isLoggedIn() && Background::shouldSync()) {
    Background::trigger();
}

/**
 * H5: Check if data directory is protected from HTTP access
 *
 * Every URL the data directory might have is probed (cashupay_data_dir_urls()), and
 * the database counts as exposed when any of them serves it. Only the real file
 * content counts: a host that answers every path with a 200 page is not serving it.
 */
function checkDataDirectoryProtection(): ?string {
    $dataUrls = cashupay_data_dir_urls();
    if ($dataUrls === []) {
        return null;
    }

    // Pin every connection to this server's own address when it is known, the same way
    // the setup probe does: a wildcard CONNECT_TO entry matches whatever form libcurl
    // gives the host, and the primary IP/port check afterwards catches any other miss.
    $serverAddr = (string)($_SERVER['SERVER_ADDR'] ?? '');
    $serverPort = (int)($_SERVER['SERVER_PORT'] ?? 0);
    $pin = filter_var($serverAddr, FILTER_VALIDATE_IP) && $serverPort > 0;
    $connectTo = $pin
        ? '::' . (str_contains($serverAddr, ':') ? '[' . $serverAddr . ']' : $serverAddr) . ':' . $serverPort
        : null;
    $serverAddrBin = $pin ? inet_pton($serverAddr) : null;

    // Probe the WAL sidecars too: they hold recently written proofs, and a rule that
    // only denies the main file leaves them downloadable. Leftover backup snapshots are
    // complete copies of the wallet, so they count as exposures as well.
    $names = ['cashupay.sqlite', 'cashupay.sqlite-wal', 'cashupay.sqlite-shm'];
    foreach (glob(Database::getDataDir() . '/backup-*.sqlite') ?: [] as $backupFile) {
        $names[] = basename($backupFile);
    }
    $exposed = [];
    foreach ($dataUrls as $dataUrl) {
        foreach ($names as $name) {
            $body = '';
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $dataUrl . '/' . $name,
                // A ranged GET, not HEAD: some servers answer HEAD from a rule that a real
                // GET would not hit, and a few bytes are enough to prove readability.
                CURLOPT_RANGE => '0-15',
                CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                // Read a few bytes and hang up, even if the server ignores the Range header.
                CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body): int {
                    $body .= $chunk;
                    return strlen($body) >= 16 ? -1 : strlen($chunk);
                },
            ] + ($connectTo !== null ? [CURLOPT_CONNECT_TO => [$connectTo]] : []) + cashupay_curl_protocol_options());

            curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $type = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
            // Note: curl_close() not needed since PHP 8.0 - handle auto-closes
            if ($pin) {
                $primaryIp = (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP);
                if ((int)curl_getinfo($ch, CURLINFO_PRIMARY_PORT) !== $serverPort
                    || $primaryIp === '' || @inet_pton($primaryIp) !== $serverAddrBin) {
                    continue; // somebody else answered: proves nothing about this server
                }
            }

            if ($httpCode === 200 || $httpCode === 206) {
                $isFile = ($name === 'cashupay.sqlite' || str_starts_with($name, 'backup-'))
                    ? str_starts_with($body, 'SQLite format 3')
                    : (!str_contains($type, 'text/html') && !str_starts_with(ltrim($body), '<'));
                if ($isFile) {
                    $exposed[] = $name;
                }
            }
        }
    }

    if (!empty($exposed)) {
        return 'Your wallet database can be downloaded from the internet (' . implode(', ', array_unique($exposed))
            . '). Anyone who downloads it can take your money. Ask your hosting provider to block'
            . ' the "' . basename(Database::getDataDir()) . '" folder from the web, or move it'
            . ' outside the website folder.';
    }

    return null;
}

/**
 * Every URL under which the web server might serve the data directory.
 *
 * Derived from the filesystem, not assumed to be "<base>/data": the WordPress plugin
 * keeps it under wp-content, and probing a path that does not exist reported "safe".
 * Two mappings, as in setup.php's setupDataDirUrlPaths(): the path below
 * DOCUMENT_ROOT, and, for a data directory inside this app's folder, the app's own URL
 * (base_url) plus the path inside it. Under an nginx/Apache `alias` or a ~userdir
 * layout the first names the wrong URL or none at all, so the folder looked
 * "outside the website" while being served (N-1).
 *
 * @return string[] URLs without a trailing slash
 */
function cashupay_data_dir_urls(): array {
    $dataDir = realpath(Database::getDataDir());
    $docRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $base = Config::getBaseUrl();
    $scheme = parse_url($base, PHP_URL_SCHEME);
    $host = parse_url($base, PHP_URL_HOST);
    if (!$dataDir || !$scheme || !$host) {
        return [];
    }
    $dataDir = str_replace(DIRECTORY_SEPARATOR, '/', $dataDir);
    $port = parse_url($base, PHP_URL_PORT);
    $origin = $scheme . '://' . $host . ($port ? ':' . $port : '');
    $encode = fn(string $path) => implode('/', array_map('rawurlencode', explode('/', '/' . trim($path, '/'))));

    $urls = [];
    if ($docRoot) {
        $docRoot = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $docRoot), '/');
        if (str_starts_with($dataDir . '/', $docRoot . '/')) {
            $urls[] = $origin . $encode(substr($dataDir, strlen($docRoot)));
        }
    }
    if (!Urls::isWordPress()) {
        // base_url is this app's folder (WordPress serves /cashupay from rewrite rules,
        // not from the plugin folder, so there it names nothing).
        $appDir = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', realpath(__DIR__) ?: __DIR__), '/');
        if (str_starts_with($dataDir . '/', $appDir . '/')) {
            $basePath = trim((string)parse_url($base, PHP_URL_PATH), '/');
            $urls[] = $origin . $encode($basePath . substr($dataDir, strlen($appDir)));
        }
    }
    return array_values(array_unique(array_map(fn($u) => rtrim($u, '/'), $urls)));
}

/**
 * The last database-exposure check, re-run at most hourly from dashboard loads.
 *
 * It used to run only at login and its answer was dropped by the browser, so a
 * downloadable wallet produced no warning at all — and one exposed after login
 * would never have been noticed either.
 */
function cashupay_data_exposure_warning(bool $force = false): ?string {
    $cached = Config::get('data_exposure_check');
    if (!$force && is_array($cached) && (time() - (int)($cached['at'] ?? 0)) < 3600) {
        return $cached['warning'] ?? null;
    }
    try {
        $warning = checkDataDirectoryProtection();
    } catch (Throwable $e) {
        $warning = $cached['warning'] ?? null;
    }
    Config::set('data_exposure_check', ['at' => time(), 'warning' => $warning]);
    return $warning;
}

// Handle API-style requests from the SPA
if (isset($_GET['api'])) {
    header('Content-Type: application/json');

    // Verify session for API requests
    Auth::initSession();
    if (!Auth::isLoggedIn()) {
        http_response_code(401);
        echo json_encode(['error' => 'Not authenticated']);
        exit;
    }

    $action = $_GET['api'];

    switch ($action) {
        case 'dashboard':
            $storeId = $_GET['store_id'] ?? null;

            // The emergency-shutdown notice rides on the update check. Fetch it from
            // dashboard loads too, so an install whose background tasks never run
            // still hears about it (hourly at most, short timeout, never throws).
            UpdateCheck::runIfDue();

            // Get all stores for selector
            $stores = Database::fetchAll("SELECT * FROM stores ORDER BY created_at DESC");

            // Ensure the internal API key EXISTS server-side (used by server-side
            // invoice creation), but never send it — or the seed — to the browser.
            foreach ($stores as &$store) {
                Auth::getOrCreateInternalApiKey($store['id']);
                $store['isConfigured'] = Config::isStoreConfigured($store['id']);
                $store = cashupay_public_store($store);
            }
            unset($store);

            // If no store selected, return stores list only
            if (!$storeId) {
                // Server-wide warnings (a missing canonical URL, a stopped background
                // runner) are not about any one store, so they must reach this branch too.
                echo json_encode([
                    'stores' => $stores,
                    'noStoreSelected' => true,
                    'version' => CASHUPAY_VERSION,
                    'update' => UpdateCheck::status(),
                    'diagnostics' => cashupay_diagnostics(null),
                ]);
                break;
            }

            // Verify store exists
            if (!Config::getStore($storeId)) {
                http_response_code(404);
                echo json_encode(['error' => 'Store not found']);
                break;
            }

            // Check if store is configured
            $storeConfigured = Config::isStoreConfigured($storeId);
            $balance = 0;
            $swapFee = 0;
            $exportAvailable = 0;
            $exportedBalance = 0;
            $accountBalances = [];
            $mintUnit = Config::getStoreMintUnit($storeId);

            // Dashboard uses LOCAL balance (no mint contact) for fast loading
            // The "balanceCached" flag tells UI to show refresh button
            $balanceCached = false;

            if ($storeConfigured) {
                // Dashboard uses offline-first balance (no mint contact)
                // This ensures dashboard loads even when mint is unreachable
                // User can click "Refresh" to contact mint and verify proof states
                $balance = Invoice::getBalance($storeId);
                $balanceCached = true;
                $exportedBalance = Invoice::getExportedBalance($storeId);

                // One withdrawal or token can only carry ecash from one mint, so "Max" is
                // the largest single account, not the total (no fee deduction: that needs
                // the mint, which the dashboard does not contact).
                $exportAvailable = Invoice::getLargestSpendableBalance($storeId);
                foreach (Invoice::getAccountBalances($storeId) as $acct) {
                    if ($acct['balance'] > 0) {
                        $accountBalances[] = [
                            'mint' => (string)parse_url($acct['mint_url'], PHP_URL_HOST),
                            'unit' => cashupay_display_unit($acct['unit']),
                            'balance' => $acct['balance'],
                            'primary' => $acct['primary'],
                        ];
                    }
                }
            }

            // Get invoices for this store
            $recentInvoices = Invoice::getByStore($storeId, null, 10);

            // Get outgoing transfers (withdrawals, auto-withdrawals, exports, donations)
            $recentTransfers = Transfer::getByStore($storeId, 10);

            // Get store details including auto-melt settings
            $store = Config::getStore($storeId);
            $autoMelt = [
                'address' => $store['auto_melt_address'] ?? '',
                'enabled' => (bool)($store['auto_melt_enabled'] ?? 0),
                'threshold' => (int)($store['auto_melt_threshold'] ?? 2000),
            ];

            // Calculate balance in sats for fiat mints (uses cached exchange rates)
            $balanceInSats = null;
            if ($storeConfigured && $balance > 0) {
                $isFiatMint = !in_array(strtolower($mintUnit), ['sat', 'sats', 'msat']);
                if ($isFiatMint) {
                    require_once __DIR__ . '/includes/rates.php';
                    try {
                        $balanceInSats = ExchangeRates::convertMintUnitToSats(
                            $balance,
                            $mintUnit,
                            $store['price_provider_primary'] ?? null,
                            $store['price_provider_secondary'] ?? null
                        );
                    } catch (Exception $e) {
                        error_log("Failed to convert balance to sats: " . $e->getMessage());
                        $balanceInSats = null;
                    }
                } else {
                    // Already in sats (or close)
                    $balanceInSats = $mintUnit === 'msat' ? intdiv($balance, 1000) : $balance;
                }
            }

            echo json_encode([
                'storeId' => $storeId,
                'storeName' => $store['name'] ?? 'Unknown',
                'storeConfigured' => $storeConfigured,
                'balance' => $balance,
                'balanceInSats' => $balanceInSats,
                'swapFee' => $swapFee,
                'exportAvailable' => $exportAvailable,
                'mintUnit' => cashupay_display_unit($mintUnit),
                'balanceCached' => $balanceCached,
                'exportedBalance' => $exportedBalance,
                'accountBalances' => $accountBalances,
                'invoices' => array_map(function ($inv) {
                    $row = Invoice::formatForApi($inv);
                    if (isset($row['mintUnit'])) {
                        $row['mintUnit'] = cashupay_display_unit($row['mintUnit']);
                    }
                    return $row;
                }, $recentInvoices),
                'transfers' => array_map(function ($t) {
                    $row = Transfer::formatForApi($t);
                    $row['unit'] = cashupay_display_unit($row['unit'] ?? 'sat');
                    return $row;
                }, $recentTransfers),
                'stores' => $stores,
                'autoMelt' => $autoMelt,
                // The admin is installable as a PWA, so a loaded page can outlive a
                // deploy by days and keep posting to endpoints that have moved. The
                // client compares this with the version it booted with and reloads.
                'version' => CASHUPAY_VERSION,
                'diagnostics' => cashupay_diagnostics($storeId),
            ]);
            break;

        case 'diagnostics':
            echo json_encode(cashupay_diagnostics($_GET['store_id'] ?? null));
            break;

        case 'price_preview':
            // What a payment request would cost, for the "Request" modal. Read-only; the
            // invoice itself is priced again on the server when it is created.
            $store = is_string($_GET['store_id'] ?? null) ? Config::getStore($_GET['store_id']) : null;
            if (!$store) {
                http_response_code(404);
                echo json_encode(['error' => 'Store not found']);
                break;
            }
            try {
                echo json_encode(cashupay_price_request($store, $_GET['amount'] ?? '', $_GET['currency'] ?? ''));
            } catch (InvalidArgumentException $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            } catch (Throwable $e) {
                error_log('CashuPayServer: price preview failed: ' . $e->getMessage());
                http_response_code(503);
                echo json_encode(['error' => ExchangeRates::UNAVAILABLE_MESSAGE, 'code' => 'rate_unavailable']);
            }
            break;

        case 'display_rate':
            // The BTC price in the store's display currency, for the fiat line under the
            // balance. Dashboard display only.
            $storeId = is_string($_GET['store_id'] ?? null) ? $_GET['store_id'] : '';
            $store = $storeId !== '' ? Config::getStore($storeId) : null;
            if (!$store) {
                http_response_code(404);
                echo json_encode(['error' => 'Store not found']);
                break;
            }
            $displayCurrency = Config::getStoreDisplayCurrency($storeId);
            if ($displayCurrency === null) {
                echo json_encode(['currency' => null]);
                break;
            }
            require_once __DIR__ . '/includes/rates.php';
            $quote = null;
            try {
                $quote = ExchangeRates::quote($displayCurrency, $store['price_provider_primary'] ?? 'coingecko',
                    $store['price_provider_secondary'] ?? 'binance');
            } catch (Throwable $e) {
                error_log('CashuPayServer: display rate failed: ' . $e->getMessage());
            }
            echo json_encode([
                'currency' => $displayCurrency,
                'rate' => $quote['rate'] ?? null,
                'ageSeconds' => $quote['ageSeconds'] ?? null,
            ]);
            break;

        case 'get_backup_mints':
            $storeId = $_GET['store_id'] ?? null;
            if (!$storeId) {
                http_response_code(400);
                echo json_encode(['error' => 'Store ID required']);
                break;
            }
            echo json_encode(Config::getStoreBackupMints($storeId));
            break;


        case 'invoices':
            $status = $_GET['status'] ?? null;
            $storeId = $_GET['store_id'] ?? null;
            $limit = min((int)($_GET['limit'] ?? 50), 100);
            $offset = (int)($_GET['offset'] ?? 0);

            $sql = "SELECT * FROM invoices";
            $params = [];
            $conditions = [];

            if ($status) {
                $conditions[] = "status = ?";
                $params[] = $status;
            }

            if ($storeId) {
                $conditions[] = "store_id = ?";
                $params[] = $storeId;
            }

            if (count($conditions) > 0) {
                $sql .= " WHERE " . implode(" AND ", $conditions);
            }

            $sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $invoices = Database::fetchAll($sql, $params);
            echo json_encode(array_map([Invoice::class, 'formatForApi'], $invoices));
            break;

        case 'alert_settings':
            // Loaded after login: the page shell is served to anyone, and the email
            // address is personal.
            echo json_encode([
                'email' => (string)Config::get('alert_email', ''),
                'npub' => (string)Config::get('alert_npub', ''),
                'senderNpub' => Alerts::serverNpub(),
            ]);
            break;

        case 'monitoring':
            // Loaded after login, like the alert settings: the private link carries a key.
            $healthKey = Health::getKey();
            echo json_encode([
                'publicUrl' => Urls::health(),
                'privateUrl' => $healthKey !== null ? Urls::health() . '?key=' . rawurlencode($healthKey) : null,
            ]);
            break;

        case 'background_checks':
            // Loaded after login: the standalone address carries the cron key.
            require_once __DIR__ . '/includes/background_runner.php';
            $bgStatus = BackgroundRunner::status();
            if (Urls::isWordPress()) {
                $site = rtrim(site_url('/'), '/');
                echo json_encode([
                    'mode' => 'wordpress',
                    'secondsAgo' => $bgStatus['secondsAgo'],
                    'hostMessage' => "Hello,\n\nmy WordPress site " . $site . " uses the CashuPay plugin, which "
                        . "relies on WordPress's scheduled tasks (WP-Cron). Could you make sure they run at least every "
                        . "5 minutes, for example with a server cron job that opens " . $site . "/wp-cron.php, and that "
                        . "the site is allowed to open its own address (loopback requests are not blocked)?\n\nThank you.",
                ]);
                break;
            }
            $cronKeyValue = (string)Config::get('cron_key', '');
            if ($cronKeyValue === '') {
                $cronKeyValue = bin2hex(random_bytes(16));
                Config::set('cron_key', $cronKeyValue);
            }
            $cronEndpoint = Urls::cron();
            echo json_encode([
                'mode' => 'standalone',
                'secondsAgo' => $bgStatus['secondsAgo'],
                'cronUrl' => $cronEndpoint . (str_contains($cronEndpoint, '?') ? '&' : '?') . 'key=' . rawurlencode($cronKeyValue),
                'cronCommand' => 'curl -s -H "X-Cron-Key: ' . $cronKeyValue . '" "' . $cronEndpoint . '" >/dev/null 2>&1',
            ]);
            break;

        case 'data_folder':
            // Not printed into the page itself: the shell is served before login, and
            // the absolute path tells a stranger where the wallet lives on disk.
            // With what the dashboard can do about a folder inside the website (UX-A10).
            require_once __DIR__ . '/includes/data_folder.php';
            echo json_encode(DataFolder::status() + ['exposed' => cashupay_data_exposure_warning() !== null]);
            break;

        case 'proxy_settings':
            $proxies = Config::get('trusted_proxies');
            echo json_encode([
                'mode' => Security::proxyMode(),
                'trustedProxies' => is_array($proxies) ? array_values($proxies) : [],
                'behindCloudflare' => Config::get('behind_cloudflare') === true,
                'seen' => Security::describeClientIp(),
            ]);
            break;

        case 'stores':
            $stores = Database::fetchAll("SELECT * FROM stores ORDER BY created_at DESC");
            $stores = array_map('cashupay_public_store', $stores);
            echo json_encode($stores);
            break;

        case 'api_keys':
            $storeId = $_GET['store_id'] ?? null;
            if (!$storeId) {
                echo json_encode([]);
                break;
            }
            $keys = Auth::getApiKeys($storeId);
            echo json_encode($keys);
            break;

        case 'export_info':
            // Read-only (a GET carries no CSRF token): what an export could move right
            // now. One token can only carry ecash from one mint, so this is the largest
            // single account, checked with the mint; the export itself syncs states.
            $storeId = $_GET['store_id'] ?? null;
            if (!is_string($storeId) || !Config::isStoreConfigured($storeId)) {
                echo json_encode(['available' => 0, 'error' => 'Store not configured']);
                break;
            }
            $displayUnit = cashupay_display_unit(Config::getStoreMintUnit($storeId));
            $account = Invoice::getFundsAccount($storeId, Invoice::getLargestSpendableBalance($storeId));

            try {
                if ($account === null) {
                    throw new \Cashu\CashuException('No wallet');
                }
                $proofs = Invoice::getUnspentProofs($storeId, $account['mint_url'], $account['unit']);
                $wallet = Invoice::getWalletForStore($storeId, $account['mint_url'], $account['unit']);
                if (!empty($proofs)) {
                    $states = $wallet->checkProofState($proofs);
                    $validProofs = [];
                    foreach ($states as $i => $state) {
                        // Only an explicit UNSPENT counts; anything else is not ours to offer.
                        if (strtoupper((string)($state['state'] ?? '')) === ProofState::UNSPENT && isset($proofs[$i])) {
                            $validProofs[] = $proofs[$i];
                        }
                    }
                    $proofs = $validProofs;
                }
                $balance = \Cashu\Wallet::sumProofs($proofs);
                $fee = $wallet->calculateFee($proofs);
                echo json_encode([
                    'available' => max(0, $balance - $fee),
                    'mintUnit' => $displayUnit,
                    'fromBackupMint' => !$account['primary'],
                ]);
            } catch (Throwable $e) {
                // Mint unreachable - fall back to offline balance with no fee calculation
                error_log("CashuPayServer: export_info check failed: " . $e->getMessage());
                echo json_encode([
                    'available' => Invoice::getLargestSpendableBalance($storeId),
                    'mintUnit' => $displayUnit,
                    'mintUnreachable' => true
                ]);
            }
            break;

        case 'proofs':
            // Return only a NON-sensitive summary. Raw proofs contain `secret` + `C`,
            // which are bearer ecash — they must never be sent to the browser.
            // See FABLE-SECURITY-AUDIT (HIGH-1 / A3).
            $storeId = $_GET['store_id'] ?? null;
            if (!$storeId || !Config::isStoreConfigured($storeId)) {
                echo json_encode(['count' => 0, 'balance' => 0]);
                break;
            }
            $wallet = Invoice::getWalletInstance($storeId);
            $rows = $wallet->getStorage()->getProofs(ProofState::UNSPENT);
            $total = 0;
            foreach ($rows as $r) { $total += (int)($r['amount'] ?? 0); }
            echo json_encode(['count' => count($rows), 'balance' => $total]);
            break;

        default:
            http_response_code(404);
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

// Handle form POSTs
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $action = $_POST['action'] ?? '';

    // Login has no authenticated session yet, but the page that posts it was served
    // with a session-bound token; requiring it stops another site from logging this
    // browser in (or burning its lockout) with a hidden form.
    if ($action === 'login') {
        $password = (string)($_POST['password'] ?? '');
        $clientIp = Security::getClientIp();

        $csrfToken = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '');
        if (!Auth::validateCsrfToken($csrfToken)) {
            // An expired session lost its token; hand out a fresh one for one retry.
            http_response_code(403);
            echo json_encode(['error' => 'This page has expired. Please try again.', 'csrfToken' => Auth::generateCsrfToken()]);
            exit;
        }

        // Counted before the password is checked, in one locked step, so parallel
        // guesses cannot slip past the lockout.
        $outcome = Auth::attemptLogin($password, $clientIp);
        if ($outcome === 'locked') {
            $remaining = Security::getLockoutRemaining($clientIp, true);
            http_response_code(429);
            echo json_encode(['error' => "Too many failed attempts. Try again in {$remaining} seconds."]);
            exit;
        }

        if ($outcome === 'ok') {

            // C1: Trigger background sync on login
            if (Background::shouldSync()) {
                Background::trigger();
            }

            // H5: Check DB protection on login
            // Fresh check at every login; the dashboard shows it as a banner.
            $securityWarning = cashupay_data_exposure_warning(true);

            echo json_encode([
                'success' => true,
                'securityWarning' => $securityWarning,
                'csrfToken' => Auth::generateCsrfToken()
            ]);
        } else {
            http_response_code(401);
            echo json_encode(['error' => 'Invalid password']);
        }
        exit;
    }

    // All other actions require authentication
    Auth::initSession();
    if (!Auth::isLoggedIn()) {
        http_response_code(401);
        echo json_encode(['error' => 'Not authenticated']);
        exit;
    }

    // M2: CSRF validation for authenticated POST requests
    $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
    if (!Auth::validateCsrfToken($csrfToken)) {
        http_response_code(403);
        echo json_encode(['error' => 'Invalid CSRF token']);
        exit;
    }

    switch ($action) {
        case 'logout':
            Auth::logout();
            echo json_encode(['success' => true]);
            break;

        case 'change_password':
            // Gated on the current password, like the seed reveal; changing it ends
            // every other session (a stolen cookie must not outlive the old password).
            try {
                if (Urls::isWordPress()) {
                    throw new Exception('In WordPress, change your WordPress password instead.');
                }
                if (!Security::checkRateLimit('change_password', Security::getClientIp(), 5)
                    || !Security::reserveLoginAttempt(Security::getClientIp())) {
                    http_response_code(429);
                    echo json_encode(['error' => 'Too many attempts. Wait a few minutes and try again.']);
                    break;
                }
                Auth::changeAdminPassword(
                    (string)($_POST['current_password'] ?? ''),
                    (string)($_POST['new_password'] ?? '')
                );
                Security::clearLoginAttempts(Security::getClientIp());
                echo json_encode(['success' => true, 'csrfToken' => Auth::generateCsrfToken()]);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'logout_everywhere':
            Auth::logoutEverywhere();
            echo json_encode(['success' => true]);
            break;

        case 'reveal_seed':
            // The seed is the wallet. A lost note otherwise means lost funds, so it can
            // be shown again — but only behind a fresh password check, never on the
            // strength of an unattended logged-in dashboard.
            try {
                $storeId = $_POST['store_id'] ?? '';
                $password = (string)($_POST['password'] ?? '');

                if (!Security::checkRateLimit('reveal_seed', Security::getClientIp(), 5)) {
                    http_response_code(429);
                    echo json_encode(['error' => 'Too many attempts. Please wait a minute.']);
                    break;
                }
                if (!Auth::verifyAdminPassword($password)) {
                    // Deliberately slow and vague.
                    usleep(500000);
                    http_response_code(403);
                    echo json_encode(['error' => 'Incorrect password']);
                    break;
                }

                $store = Config::getStore($storeId);
                if (!$store || empty($store['seed_phrase'])) {
                    http_response_code(404);
                    echo json_encode(['error' => 'Store not found or has no wallet']);
                    break;
                }

                error_log("CashuPayServer: seed phrase revealed for store {$storeId} from " . Security::getClientIp());
                echo json_encode(['seedPhrase' => $store['seed_phrase']]);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'rotate_health_key':
            // Creates the private monitoring link, or replaces it (the old one stops working).
            $healthKey = Health::rotateKey();
            echo json_encode(['success' => true, 'privateUrl' => Urls::health() . '?key=' . rawurlencode($healthKey)]);
            break;

        case 'delete_health_key':
            Health::deleteKey();
            echo json_encode(['success' => true]);
            break;

        case 'save_alerts':
            try {
                $email = trim((string)($_POST['email'] ?? ''));
                $npub = trim((string)($_POST['npub'] ?? ''));
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('That email address does not look right.');
                }
                if ($npub !== '') {
                    Alerts::npubToHex($npub); // throws with a plain message on a typo
                }
                Config::set('alert_email', $email);
                Config::set('alert_npub', $npub);
                $message = $email === '' && $npub === '' ? 'Alerts are off.' : 'Saved.';
                if (!empty($_POST['test']) && ($email !== '' || $npub !== '')) {
                    if (!Security::checkRateLimit('test_alert', Security::getClientIp(), 3)) {
                        throw new InvalidArgumentException('Saved. Wait a minute before sending another test.');
                    }
                    $sent = Alerts::deliver('CashuPayServer test alert',
                        'This is a test alert from your CashuPayServer. If you can read this, alerts work.');
                    $message = $sent['sent'] > 0
                        ? 'Saved. Test alert sent by ' . implode(' and ', $sent['channels']) . '.'
                            . ($sent['errors'] ? ' Not sent: ' . implode('; ', $sent['errors']) . '.' : '')
                        : 'Saved, but the test alert could not be sent: ' . implode('; ', $sent['errors']) . '.';
                }
                echo json_encode(['success' => true, 'message' => $message]);
            } catch (InvalidArgumentException $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'recovery_kit':
            // The recovery words plus every mint the store has used (R8). A real form post
            // (the answer is a page or a file), behind the same fresh password check as
            // showing the seed phrase.
            $kitStore = Config::getStore((string)($_POST['store_id'] ?? ''));
            if (!Security::checkRateLimit('reveal_seed', Security::getClientIp(), 5)) {
                http_response_code(429);
                echo json_encode(['error' => 'Too many attempts. Please wait a minute.']);
                break;
            }
            if (!Auth::verifyAdminPassword((string)($_POST['password'] ?? ''))) {
                usleep(500000);
                http_response_code(403);
                header('Content-Type: text/html; charset=utf-8');
                echo '<!DOCTYPE html><p style="font-family:sans-serif">Incorrect password. Close this tab and try again.</p>';
                break;
            }
            if (!$kitStore || empty($kitStore['seed_phrase'])) {
                http_response_code(404);
                echo json_encode(['error' => 'Store not found or has no wallet']);
                break;
            }
            // The payload first: a sheet that failed to build must not count as taken
            // (UX-F6). A downloaded file is kept; a page only once the operator says so,
            // with the button at its foot (recovery_kit_taken).
            error_log("CashuPayServer: recovery sheet made for store {$kitStore['id']} from " . Security::getClientIp());
            if (($_POST['format'] ?? '') === 'text') {
                $kitPayload = RecoveryKit::text($kitStore);
                RecoveryKit::markTaken((string)$kitStore['id']);
                header_remove('Content-Type');
                header('Content-Type: text/plain; charset=utf-8');
                header('Content-Disposition: attachment; filename="cashupay-recovery-'
                    . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$kitStore['name']) . '.txt"');
            } else {
                $kitPayload = RecoveryKit::html($kitStore, Auth::generateCsrfToken());
                header_remove('Content-Type');
                header('Content-Type: text/html; charset=utf-8');
            }
            echo $kitPayload;
            exit;

        case 'recovery_kit_taken':
            // "I have printed or saved this sheet", posted from the sheet itself (CSRF
            // checked like every action). Marks the mint list the sheet showed, not
            // today's, so a mint added since still asks for a new sheet.
            $kitStore = Config::getStore((string)($_POST['store_id'] ?? ''));
            $kitFingerprint = (string)($_POST['fingerprint'] ?? '');
            header_remove('Content-Type');
            header('Content-Type: text/html; charset=utf-8');
            if (!$kitStore || !preg_match('/^[0-9a-f]{64}$/', $kitFingerprint)) {
                http_response_code(400);
                echo '<!DOCTYPE html><p style="font-family:sans-serif">This sheet could not be matched to a store. Make a new one from the dashboard.</p>';
                exit;
            }
            RecoveryKit::markTaken((string)$kitStore['id'], $kitFingerprint);
            error_log("CashuPayServer: recovery sheet confirmed kept for store {$kitStore['id']}");
            echo '<!DOCTYPE html><meta charset="utf-8"><p style="font-family:sans-serif">Thank you. The dashboard will stop '
                . 'reminding you until the list of mints changes. Keep the sheet somewhere safe. You can close this tab.</p>';
            exit;

        case 'download_backup':
            // A consistent snapshot of a WAL-mode database. Copying the .sqlite file
            // alone can miss recent writes still in the -wal sidecar, and the seed alone
            // does not restore invoices, keys, webhooks, journals or configuration.
            try {
                if (!Security::checkRateLimit('backup', Security::getClientIp(), 3)) {
                    http_response_code(429);
                    echo json_encode(['error' => 'Too many backup requests. Please wait.']);
                    break;
                }
                if (!Auth::verifyAdminPassword((string)($_POST['password'] ?? ''))) {
                    usleep(500000);
                    http_response_code(403);
                    echo json_encode(['error' => 'Incorrect password']);
                    break;
                }

                @set_time_limit(0);
                $snapshot = Database::getDataDir() . '/backup-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sqlite';
                // If the browser disconnects mid-download, PHP stops the script and the
                // unlink at the end never runs, leaving a complete unencrypted copy of the
                // wallet (every unspent proof, every seed) in the data folder (MINIMAX 4.2).
                // The shutdown hook removes it on every way out; the background task also
                // sweeps older leftovers.
                register_shutdown_function(static function () use ($snapshot): void {
                    if (is_file($snapshot)) {
                        @unlink($snapshot);
                    }
                });
                Database::getInstance()->exec('VACUUM INTO ' . Database::getInstance()->quote($snapshot));
                @chmod($snapshot, 0600);

                $name = 'cashupay-backup-' . date('Ymd-His') . '.sqlite';
                header_remove('Content-Type');
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="' . $name . '"');
                header('Content-Length: ' . (string)filesize($snapshot));
                header('X-Content-Type-Options: nosniff');
                readfile($snapshot);
                @unlink($snapshot); // it holds spendable proofs; do not leave it lying around
                exit;
            } catch (Throwable $e) {
                http_response_code(500);
                echo json_encode(['error' => 'Backup failed: ' . $e->getMessage()]);
            }
            break;

        case 'move_data_folder':
            // Move the wallet's data folder out of the website (UX-A10): password-confirmed,
            // and refused while a payment or withdrawal is under way (includes/data_folder.php).
            require_once __DIR__ . '/includes/data_folder.php';
            if (!Security::checkRateLimit('move_data_folder', Security::getClientIp(), 3)) {
                http_response_code(429);
                echo json_encode(['error' => 'Too many attempts. Please wait a minute.']);
                break;
            }
            if (!Auth::verifyAdminPassword((string)($_POST['password'] ?? ''))) {
                usleep(500000);
                http_response_code(403);
                echo json_encode(['error' => 'Incorrect password']);
                break;
            }
            $moveResult = DataFolder::move();
            if ($moveResult['ok']) {
                echo json_encode(['success' => true, 'path' => $moveResult['path']]);
            } else {
                http_response_code(!empty($moveResult['busy']) ? 409 : 400);
                echo json_encode(['error' => $moveResult['error'], 'busy' => !empty($moveResult['busy']),
                    'hostHelp' => $moveResult['hostHelp'] ?? null]);
            }
            break;

        case 'save_proxy_settings':
            // Which hops may tell us the visitor's real address (login limits and rate
            // limits are per address). "auto" works on typical hosting with no setup.
            try {
                $mode = (string)($_POST['mode'] ?? 'auto');
                if (!in_array($mode, ['auto', 'direct', 'custom'], true)) {
                    throw new Exception('Choose one of the options.');
                }
                $entries = [];
                foreach (preg_split('/[\s,]+/', (string)($_POST['trusted_proxies'] ?? '')) as $raw) {
                    if ($raw === '') {
                        continue;
                    }
                    $problem = Security::proxyEntryProblem($raw);
                    if ($problem !== null) {
                        throw new Exception($problem);
                    }
                    $entries[] = Security::normalizeProxyEntry($raw);
                }
                Config::set('proxy_mode', $mode);
                // Only "Only these proxies" uses the list. Keeping a stale range in the
                // other modes hides it from the operator while it is still in force.
                Config::set('trusted_proxies', $mode === 'custom' ? array_values(array_unique($entries)) : []);
                Config::set('behind_cloudflare', ($_POST['behind_cloudflare'] ?? '') === '1');
                Config::clearCache();
                echo json_encode(['success' => true, 'seen' => Security::describeClientIp()]);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'save_base_url':
            // Pins the origin used for generated links and for the credential-bearing
            // background self-request. Only the operator can set it, and only to a plain
            // HTTP(S) origin — never to something derived from the request itself.
            try {
                $baseUrl = trim((string)($_POST['base_url'] ?? ''));
                if ($baseUrl === '' || !Security::isSafeAppBaseUrl($baseUrl)) {
                    http_response_code(400);
                    echo json_encode(['error' => 'Enter a full http(s) URL for this server']);
                    break;
                }
                // A pinned address on another host would send the background key and
                // every payment link there. Ask before pinning anything but the host
                // this dashboard is being used on.
                $requestHost = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
                $pinnedHost = strtolower((string)parse_url($baseUrl, PHP_URL_HOST));
                if ($requestHost !== '' && $pinnedHost !== $requestHost && ($_POST['confirm_other_host'] ?? '') !== '1') {
                    http_response_code(409);
                    echo json_encode([
                        'error' => "That address is on {$pinnedHost}, but you are using this dashboard on {$requestHost}.",
                        'confirmOtherHost' => true,
                    ]);
                    break;
                }
                Config::set('base_url', rtrim($baseUrl, '/'));
                Config::clearCache();
                echo json_encode(['success' => true, 'baseUrl' => rtrim($baseUrl, '/')]);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'transfer_token':
            // Re-display a token that was handed out. It is bearer money, so it stays
            // available for as long as nobody has cashed it in — a lost QR code should
            // not mean lost funds.
            try {
                $row = Transfer::getById((string)($_POST['id'] ?? ''));
                if (!$row || empty($row['token'])) {
                    http_response_code(404);
                    echo json_encode(['error' => 'No token stored for this transfer']);
                    break;
                }
                echo json_encode([
                    'token' => $row['token'],
                    'amount' => (int)$row['amount'],
                    'unit' => $row['unit'],
                    'type' => $row['type'],
                ]);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'check_transfer':
            // Ask the mint whether this token has been cashed in yet.
            try {
                $row = Transfer::getById((string)($_POST['id'] ?? ''));
                if (!$row) {
                    http_response_code(404);
                    echo json_encode(['error' => 'Transfer not found']);
                    break;
                }
                if (($row['status'] ?? '') !== Transfer::STATUS_PENDING) {
                    // A finished row is history. Re-checking a token the operator already
                    // took back must not flip it to completed again (MINIMAX 4.18).
                    echo json_encode([
                        'status' => $row['status'],
                        'message' => 'This transfer is already finished. Nothing was changed.',
                    ]);
                    break;
                }
                // Only token-style transfers carry proof secrets in `reference`; a
                // withdrawal's reference is its melt quote and is checked by the cron.
                $secrets = in_array($row['type'], Transfer::TOKEN_TYPES, true)
                    ? array_values(array_filter(explode(',', (string)($row['reference'] ?? ''))))
                    : [];
                if (empty($secrets)) {
                    echo json_encode(['status' => $row['status'], 'message' => 'Nothing to check for this transfer.']);
                    break;
                }

                // Ask the mint the token came from (the row records it), not whichever
                // mint is the primary now: a mint answers "unspent" for proofs it never
                // issued, so the wrong one said "nobody has cashed this in" forever.
                [$rowMint, $rowUnit] = cashupay_transfer_account($row);
                $states = Invoice::checkProofStatesBySecrets($row['store_id'], $secrets, $rowMint, $rowUnit);
                $spent = count(array_filter($states, fn($st) => $st === ProofState::SPENT));

                if ($spent === count($secrets)) {
                    Transfer::complete($row['id'], (int)$row['amount']);
                    Invoice::markProofsSpent($row['store_id'], $secrets, $rowMint, $rowUnit);
                    echo json_encode([
                        'status' => Transfer::STATUS_COMPLETED,
                        'message' => 'This token has been cashed in. Marked as completed.',
                    ]);
                } elseif ($spent === 0) {
                    echo json_encode([
                        'status' => $row['status'],
                        'reclaimable' => true,
                        'message' => 'Nobody has cashed this in yet. You can show the token again, or take the money back.',
                    ]);
                } else {
                    echo json_encode([
                        'status' => $row['status'],
                        'message' => "Partly cashed in ({$spent} of " . count($secrets) . "). Leave it for now; it will resolve itself.",
                    ]);
                }
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => 'Could not reach the mint to check: ' . $e->getMessage()]);
            }
            break;

        case 'reclaim_transfer':
            // Take back an unclaimed token by swapping its ecash for fresh ecash, which
            // kills the old token at the mint. Anything less would leave two valid
            // claims on the same money.
            $reclaimLock = null;
            try {
                $row = Transfer::getById((string)($_POST['id'] ?? ''));
                if (!$row) {
                    http_response_code(404);
                    echo json_encode(['error' => 'Transfer not found']);
                    break;
                }
                if ($row['status'] !== Transfer::STATUS_PENDING) {
                    http_response_code(409);
                    echo json_encode(['error' => 'This transfer is already ' . $row['status'] . '.']);
                    break;
                }
                if (!in_array($row['type'], Transfer::TOKEN_TYPES, true)) {
                    http_response_code(409);
                    echo json_encode(['error' => 'Only a token can be taken back. A withdrawal resolves on its own.']);
                    break;
                }

                $reclaimLock = cashupay_acquire_lock('funds_' . $row['store_id']);
                if (!$reclaimLock) {
                    http_response_code(409);
                    echo json_encode(['error' => 'Another outgoing operation is in progress. Try again in a moment.']);
                    break;
                }

                @set_time_limit(0);
                $secrets = array_values(array_filter(explode(',', (string)($row['reference'] ?? ''))));
                [$rowMint, $rowUnit] = cashupay_transfer_account($row);
                $recovered = Invoice::reclaimExportedProofs($row['store_id'], $secrets, $rowMint, $rowUnit);

                Transfer::fail($row['id'], 'Taken back by the operator; the token no longer works');
                // The mint charges to move ecash, and on a small token that charge can be
                // the whole amount. Say so, rather than reporting "0 sat is back in your
                // balance" and leaving the operator to wonder where it went.
                $charged = (int)$row['amount'] - $recovered;
                if ($recovered <= 0) {
                    $message = 'The old token no longer works, so nothing is left outstanding. '
                        . 'This was too small to be worth moving — the mint\'s charge for it was '
                        . 'the whole amount — so your balance is unchanged.';
                } elseif ($charged > 0) {
                    $message = "{$recovered} {$row['unit']} is back in your balance "
                        . "(the mint charged {$charged} {$row['unit']} to move it). "
                        . 'The old token no longer works.';
                } else {
                    $message = "{$recovered} {$row['unit']} is back in your balance. The old token no longer works.";
                }
                echo json_encode([
                    'success' => true,
                    'amount' => $recovered,
                    'unit' => $row['unit'],
                    'message' => $message,
                ]);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            } finally {
                cashupay_release_lock($reclaimLock ?? null);
            }
            break;

        case 'redeliver_webhook':
            // "Tell the shop again": put one unacknowledged notification back in the
            // outbox with a fresh retry budget, then try to send it right away.
            $deliveryId = is_string($_POST['delivery_id'] ?? null) ? $_POST['delivery_id'] : '';
            $owner = $deliveryId === '' ? null : Database::fetchOne(
                'SELECT w.store_id FROM webhook_deliveries d JOIN webhooks w ON w.id = d.webhook_id WHERE d.id = ?',
                [$deliveryId]
            );
            if ($owner === null || !WebhookSender::requeueForStore($deliveryId, (string)$owner['store_id'])) {
                http_response_code(404);
                echo json_encode(['error' => 'This notification can no longer be sent (it was already delivered, or the shop connection was removed).']);
                break;
            }
            try {
                WebhookSender::deliverPending(1); // one send, so the click answers within seconds
            } catch (Throwable $e) {
                // Queued either way; background checks keep trying.
                error_log('CashuPayServer: immediate redelivery failed: ' . $e->getMessage());
            }
            $after = Database::fetchOne('SELECT delivered_at FROM webhook_deliveries WHERE id = ?', [$deliveryId]);
            echo json_encode(['success' => true, 'delivered' => !empty($after['delivered_at'])]);
            break;

        case 'dismiss_skipped_mints':
            // "Got it" on the notice that a mint is skipped for new payments.
            $storeId = is_string($_POST['store_id'] ?? null) ? $_POST['store_id'] : '';
            if ($storeId === '' || !Invoice::dismissSkippedMints($storeId)) {
                http_response_code(404);
                echo json_encode(['error' => 'Nothing to dismiss for this store.']);
                break;
            }
            echo json_encode(['success' => true]);
            break;

        case 'dismiss_abandoned_keysets':
            // "Got it" on the notice that a mint dropped old records during recovery.
            $storeId = is_string($_POST['store_id'] ?? null) ? $_POST['store_id'] : '';
            if ($storeId === '' || !Invoice::dismissAbandonedKeysets($storeId)) {
                http_response_code(404);
                echo json_encode(['error' => 'Nothing to dismiss for this store.']);
                break;
            }
            echo json_encode(['success' => true]);
            break;

        case 'run_background':
            // "Run now": the same leased runner cron uses, so what an operator triggers
            // here is exactly what a scheduled tick does.
            require_once __DIR__ . '/includes/background_runner.php';
            // Finish even if the browser goes away: these tasks move money, and an
            // abandoned run would also leave its lease held until it expires.
            ignore_user_abort(true);
            @set_time_limit(0);
            echo json_encode(BackgroundRunner::run(20));
            break;

        case 'create_invoice':
            // Server-side invoice creation for the admin "Request" feature.
            // Runs under the admin session, so no API key is exposed to the browser.
            try {
                $storeId = is_string($_POST['store_id'] ?? null) ? $_POST['store_id'] : '';
                $memo = trim(is_string($_POST['memo'] ?? null) ? $_POST['memo'] : '');
                $redirect = is_string($_POST['redirect'] ?? null) ? $_POST['redirect'] : '';

                if ($storeId === '' || !Config::isStoreConfigured($storeId)) {
                    throw new Exception('Store not configured');
                }
                // The amount and currency as the operator typed them, priced here. The
                // browser's preview figure is only used to notice that the rate moved
                // since the operator saw it; it never becomes the invoice amount.
                $priced = cashupay_price_request(Config::getStore($storeId), $_POST['amount'] ?? '',
                    $_POST['currency'] ?? '');
                $expected = $_POST['expected_amount'] ?? '';
                if ($priced['converted'] && is_string($expected) && $expected !== '') {
                    if (!ctype_digit($expected)) {
                        throw new InvalidArgumentException('Invalid amount');
                    }
                    $seen = (int)$expected;
                    if (abs($priced['amountInMintUnit'] - $seen) > max(1, intdiv($seen * 2, 100))) {
                        http_response_code(409);
                        echo json_encode([
                            'error' => 'The exchange rate changed since the amount was shown. Check the new amount and press the button again.',
                            'code' => 'rate_changed',
                            'preview' => $priced,
                        ]);
                        break;
                    }
                }
                // Only allow same-origin http(s) redirect targets (no javascript:/data:).
                $checkout = null;
                if ($redirect !== '' && Security::isSafePublicHttpUrl($redirect, true)) {
                    $checkout = ['redirectURL' => $redirect, 'redirectAutomatically' => true];
                }

                $options = [
                    'amount' => $priced['amount'],
                    'currency' => $priced['currency'],
                    // The figure guarded above, not a second conversion at a newer rate.
                    '_priced' => [
                        'amount_in_mint_unit' => $priced['amountInMintUnit'],
                        'mint_unit' => strtolower((string)(Config::getStore($storeId)['mint_unit'] ?? 'sat')),
                    ],
                ];
                if ($memo !== '') {
                    $options['metadata'] = ['itemDesc' => $memo];
                }
                if ($checkout !== null) {
                    $options['checkout'] = $checkout;
                }

                $invoice = Invoice::create($storeId, $options);
                echo json_encode(Invoice::formatForApi($invoice));
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'save_update_check':
            // The operator's call, and it takes effect on the next run rather than
            // reaching out now: a settings toggle should not make a network request.
            Config::set('update_check_enabled', !empty($_POST['enabled']) && $_POST['enabled'] !== 'false');
            echo json_encode([
                'success' => true,
                'enabled' => UpdateCheck::enabled(),
                'update' => UpdateCheck::status(),
            ]);
            break;

        case 'save_url_mode':
            $mode = $_POST['mode'] ?? 'router';
            if (in_array($mode, ['direct', 'router'])) {
                Config::set('url_mode', $mode);
                echo json_encode([
                    'success' => true,
                    'mode' => $mode,
                    'serverUrl' => Urls::server()
                ]);
            } else {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid mode']);
            }
            break;

        case 'create_store':
            try {
                $name = trim((string)($_POST['name'] ?? 'New Store'));
                $mintUrl = isset($_POST['mint_url']) && $_POST['mint_url'] !== ''
                    ? Config::normalizeMintUrl(MintHelpers::assertSafeMintUrl((string)$_POST['mint_url']))
                    : null;
                $mintUnit = Config::validUnit((string)($_POST['mint_unit'] ?? 'sat'));
                $seedPhrase = $_POST['seed_phrase'] ?? null;
                $exchangeFee = (float)($_POST['exchange_fee_percent'] ?? 0);
                $primaryProvider = $_POST['price_provider_primary'] ?? 'coingecko';
                $secondaryProvider = $_POST['price_provider_secondary'] ?? 'binance';

                // A failed wallet restore leaves a resumable store. Reusing the exact
                // same name, mint, unit, and seed resumes it instead of creating another.
                $existingStore = Database::fetchOne(
                    "SELECT * FROM stores WHERE LOWER(name) = LOWER(?)",
                    [$name]
                );

                // If mint URL provided, test connection
                if ($mintUrl) {
                    $test = Config::testMintConnection($mintUrl);
                    if (!$test['success']) {
                        throw new Exception('Cannot connect to mint: ' . $test['error']);
                    }
                    // A test mint or a keysets-v3-only mint is refused now, not at the
                    // first payment.
                    MintHelpers::assertMintUsable($mintUrl, $mintUnit);
                }

                // Generate seed phrase if not provided
                if ($mintUrl && !$seedPhrase) {
                    require_once __DIR__ . '/cashu-wallet-php/CashuWallet.php';
                    $seedPhrase = \Cashu\Mnemonic::generate();
                }

                $resuming = false;
                if ($existingStore) {
                    $resuming = rtrim((string)$existingStore['mint_url'], '/') === rtrim((string)$mintUrl, '/')
                        && strtolower((string)$existingStore['mint_unit']) === strtolower((string)$mintUnit)
                        && hash_equals((string)$existingStore['seed_phrase'], (string)$seedPhrase);
                    if (!$resuming) {
                        throw new Exception('A store with this name already exists.');
                    }
                }

                // Check for duplicate seed phrase (critical - same seed with different units = lost funds).
                // Compare canonically: the wallet normalizes case and whitespace before
                // deriving, so "abandon  ABOUT" and "abandon about" are the same wallet
                // even though the raw strings differ. Two stores on one seed do not have
                // separate funds — only separate bookkeeping for the same money.
                if ($seedPhrase) {
                    $clash = Config::storeUsingSeed($seedPhrase, $existingStore['id'] ?? null);
                    if ($clash) {
                        throw new Exception("This seed phrase is already used by store: {$clash['name']}. Using the same seed for multiple stores can result in lost funds.");
                    }
                }

                $storeId = $resuming ? $existingStore['id'] : Database::generateId('store');
                if (!$resuming) {
                    Database::insert('stores', [
                        'id' => $storeId,
                        'name' => $name,
                        'wallet_account_id' => Database::generateWalletAccountId(),
                        'mint_url' => $mintUrl,
                        'mint_unit' => $mintUnit,
                        'seed_phrase' => $seedPhrase,
                        'exchange_fee_percent' => $exchangeFee,
                        'price_provider_primary' => $primaryProvider,
                        'price_provider_secondary' => $secondaryProvider,
                        'created_at' => Database::timestamp(),
                    ]);
                }

                if ($mintUrl && $seedPhrase) {
                    $existingSeed = isset($_POST['seed_phrase']) && $_POST['seed_phrase'] !== '';
                    $recoveryWarning = null;
                    try {
                        $wallet = Invoice::initializeWalletForStore($storeId, $existingSeed);
                        if ($existingSeed && $wallet->requiresRecovery()) {
                            // Bounded: without GMP the full scan outlasts any request.
                            // The background runner finishes it; until then this store
                            // does not hand out invoices it could not collect.
                            $recovery = Invoice::advanceStoreRecovery($storeId, 15.0);
                            if ($recovery['error'] !== null) {
                                throw new Exception($recovery['error']);
                            }
                            if (!$recovery['ready']) {
                                $recoveryWarning = RECOVERY_IN_PROGRESS_MESSAGE;
                            }
                        }
                    } catch (Throwable $e) {
                        http_response_code(409);
                        echo json_encode([
                            'error' => 'wallet_recovery_required',
                            'message' => $e->getMessage(),
                            'id' => $storeId,
                            'name' => $name,
                            'seedPhrase' => $seedPhrase,
                            'recoveryRequired' => true,
                        ]);
                        break;
                    }
                }

                echo json_encode([
                    'id' => $storeId,
                    'name' => $name,
                    'warning' => $recoveryWarning ?? null,
                    'isConfigured' => !empty($mintUrl) && !empty($seedPhrase),
                    'seedPhrase' => $seedPhrase, // Show once for backup
                ]);
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'update_store':
            try {
                $storeId = $_POST['store_id'] ?? '';
                if (!$storeId) {
                    throw new Exception('Store ID required');
                }

                $store = Config::getStore($storeId);
                if (!$store) {
                    throw new Exception('Store not found');
                }

                $updates = [];

                if (isset($_POST['name'])) {
                    $updates['name'] = $_POST['name'];
                }
                if (isset($_POST['mint_url'])) {
                    $mintUrl = (string)$_POST['mint_url'];
                    if ($mintUrl) {
                        // Refuse private/internal addresses before the server fetches it.
                        $mintUrl = MintHelpers::assertSafeMintUrl($mintUrl);
                        $test = Config::testMintConnection($mintUrl);
                        if (!$test['success']) {
                            throw new Exception('Cannot connect to mint: ' . $test['error']);
                        }
                    }
                    $updates['mint_url'] = $mintUrl;
                }
                if (isset($_POST['mint_unit'])) {
                    $updates['mint_unit'] = $_POST['mint_unit'];
                }
                // A new mint or unit must be able to take payments: refuse a test mint or
                // a keysets-v3-only one here rather than at the first checkout. Only on an
                // actual change: saving other settings (a payout address, say) must keep
                // working for a store whose current mint became unusable, so its money can
                // still be moved out.
                $checkUrl = (string)($updates['mint_url'] ?? $store['mint_url'] ?? '');
                $checkUnit = strtolower((string)($updates['mint_unit'] ?? $store['mint_unit'] ?? 'sat'));
                if ($checkUrl !== ''
                    && (rtrim($checkUrl, '/') !== rtrim((string)($store['mint_url'] ?? ''), '/')
                        || $checkUnit !== strtolower((string)($store['mint_unit'] ?? 'sat')))) {
                    MintHelpers::assertMintUsable($checkUrl, $checkUnit);
                }
                if (isset($_POST['seed_phrase'])) {
                    $updates['seed_phrase'] = $_POST['seed_phrase'];
                }
                if (isset($_POST['exchange_fee_percent'])) {
                    $updates['exchange_fee_percent'] = (float)$_POST['exchange_fee_percent'];
                }
                if (isset($_POST['price_provider_primary'])) {
                    $updates['price_provider_primary'] = $_POST['price_provider_primary'];
                }
                if (isset($_POST['price_provider_secondary'])) {
                    $updates['price_provider_secondary'] = $_POST['price_provider_secondary'];
                }
                if (array_key_exists('display_currency', $_POST)) {
                    // Whitelisted in Config::updateStore(); anything else is a 400.
                    $updates['display_currency'] = $_POST['display_currency'];
                }

                // A mint/unit change is decided and saved under the store's funds lock, so
                // an automatic withdrawal cannot start on the old account between the
                // checks below and the switch (UX-F7). The store is read again under it.
                $fundsLock = null;
                if (array_key_exists('mint_url', $updates) || array_key_exists('mint_unit', $updates)) {
                    $fundsLock = cashupay_acquire_lock('funds_' . $storeId);
                    if (!$fundsLock) {
                        http_response_code(409);
                        // Plain text in 'error': the mint form shows that field as is.
                        echo json_encode(['error' => 'A withdrawal or export for this store is running. Try again in a minute.']);
                        break;
                    }
                    $store = Config::getStore($storeId);
                    if (!$store) {
                        cashupay_release_lock($fundsLock);
                        throw new Exception('Store not found');
                    }
                }
                try {
                    // Changing the mint URL or unit points the store at a new wallet
                    // namespace (namespace = hash(mint_url, unit, account)), stranding
                    // any funds held at the current mint — they stay in the DB but
                    // become invisible/unspendable through this store. It is not
                    // refused: warn (with the balance that would be stranded) and let
                    // the operator confirm; the funds stay recoverable afterwards.
                    $mintChanged = array_key_exists('mint_url', $updates)
                        && rtrim((string)$updates['mint_url'], '/') !== rtrim((string)($store['mint_url'] ?? ''), '/');
                    $unitChanged = array_key_exists('mint_unit', $updates)
                        && strtolower((string)$updates['mint_unit']) !== strtolower((string)($store['mint_unit'] ?? 'sat'));
                    $confirmStranding = isset($_POST['confirm_stranding']) && $_POST['confirm_stranding'] === '1';
                    // Still true when the old mint is kept as a backup: the balance stays
                    // tracked and recoverable, but getUnspentProofs() reads the primary
                    // account only, so it does leave this store's spendable view.
                    $wouldStrand = ($mintChanged || $unitChanged) && Config::isStoreWalletInitialized($storeId);

                    // A zero balance does not mean nothing is outstanding. Recovery only
                    // visits the account a store currently points at, so switching away
                    // while a payment may still arrive, a withdrawal is in flight, or an
                    // exported token is unredeemed leaves that work with no owner. Those
                    // are blocked outright rather than offered as a choice: an operator
                    // cannot be expected to weigh "an in-flight melt journal" against a
                    // mint change.
                    // Keeping the outgoing mint as a backup changes everything: recovery
                    // enumerates a store's *configured* accounts, so an account that stays on
                    // the list is still visited, still reconciled, and nothing is orphaned.
                    // The block below exists to prevent stranding, so it should not fire when
                    // stranding is impossible.
                    $currentMint = rtrim((string)($store['mint_url'] ?? ''), '/');
                    $currentUnit = strtolower((string)($store['mint_unit'] ?? 'sat'));
                    $oldMintRetained = Config::isMintRetainedAsBackup($storeId, $currentMint, $currentUnit);

                    if (($mintChanged || $unitChanged) && !$oldMintRetained) {
                        $blockers = StoreSafety::deletionBlockers($storeId, false);
                        if (!empty($blockers)) {
                            http_response_code(409);
                            echo json_encode([
                                'error' => 'mint_change_blocked',
                                'blockers' => $blockers,
                                'message' => 'This store still has payments or transfers in progress: '
                                    . implode('; ', $blockers)
                                    . '. Switching mints now would leave them with nowhere to go. '
                                    . 'Wait until they finish, then try again.',
                            ]);
                            break;
                        }
                    }

                    if ($wouldStrand && !$confirmStranding) {
                        $strandedBalance = 0;
                        try {
                            $strandedBalance = Invoice::getBalance($storeId);
                        } catch (Throwable $e) {
                            $strandedBalance = -1; // could not verify — warn to be safe
                        }
                        http_response_code(409);
                        echo json_encode([
                            'error' => 'mint_change_strands_funds',
                            'balance' => max(0, $strandedBalance),
                            'balanceUnknown' => $strandedBalance < 0,
                            'currentMint' => $store['mint_url'] ?? null,
                            'currentUnit' => $store['mint_unit'] ?? 'sat',
                            'newMint' => array_key_exists('mint_url', $updates) ? $updates['mint_url'] : ($store['mint_url'] ?? null),
                            'newUnit' => array_key_exists('mint_unit', $updates) ? $updates['mint_unit'] : ($store['mint_unit'] ?? 'sat'),
                            'message' => 'Changing this store\'s mint or unit will make its current balance invisible and unspendable through this store. Export the balance first, or confirm to change anyway (the funds stay recoverable under "Recover funds from a previous mint").',
                        ]);
                        break;
                    }

                    if (($mintChanged || $unitChanged) && $oldMintRetained) {
                        error_log(
                            "CashuPayServer: store {$storeId} switched primary mint from {$currentMint}; "
                            . 'the old mint is retained as a backup so its funds stay tracked'
                        );
                    }

                    // Allow the mint/unit change only when the operator confirmed the
                    // stranding warning; seed changes remain permanently blocked.
                    Config::updateStore($storeId, $updates, $wouldStrand && $confirmStranding);
                } finally {
                    cashupay_release_lock($fundsLock);
                }

                // A new mint means a new wallet namespace, and an empty namespace has no
                // seed bound to it yet. Binding it is a deliberate act the library refuses
                // to guess at, so without this the store looked fine and then failed on its
                // first payment with a message about seed fingerprints. The seed already
                // exists, so restore is the right mode: it adopts the seed and picks up any
                // ecash this seed already has at that mint. Restore mode cannot mint until
                // restore() completes, so run it now; if it does not finish, the background
                // runner retries before polling invoices.
                $walletWarning = null;
                if ($mintChanged || $unitChanged) {
                    try {
                        if (!Invoice::readyStoreWallet($storeId, 15.0)) {
                            $walletWarning = RECOVERY_IN_PROGRESS_MESSAGE;
                        }
                    } catch (Throwable $e) {
                        error_log("CashuPayServer: could not initialize wallet for {$storeId} after mint change: " . $e->getMessage());
                        $walletWarning = 'The new mint is saved, but this server could not reach it to '
                            . 'finish setting up. Check the mint address; payments will not work until '
                            . 'it responds.';
                    }
                }

                echo json_encode([
                    'success' => true,
                    'isConfigured' => Config::isStoreConfigured($storeId),
                ] + ($walletWarning !== null ? ['warning' => $walletWarning] : []));
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'generate_seed':
            require_once __DIR__ . '/cashu-wallet-php/CashuWallet.php';
            echo json_encode(['seedPhrase' => \Cashu\Mnemonic::generate()]);
            break;

        case 'validate_seed':
            try {
                $seedPhrase = $_POST['seed_phrase'] ?? '';
                if (empty($seedPhrase)) {
                    throw new Exception('Seed phrase required');
                }

                // Check for duplicate seed phrase, canonically (see create_store).
                $canonical = static fn(string $seed): string =>
                    preg_replace('/\s+/', ' ', mb_strtolower(trim($seed)));
                $candidate = $canonical($seedPhrase);
                $existing = null;
                foreach (Database::fetchAll("SELECT id, name, seed_phrase FROM stores WHERE seed_phrase IS NOT NULL") as $row) {
                    if (hash_equals($canonical((string)$row['seed_phrase']), $candidate)) {
                        $existing = $row;
                        break;
                    }
                }

                if ($existing) {
                    echo json_encode([
                        'valid' => false,
                        'error' => "This seed phrase is already used by store: {$existing['name']}",
                        'existingStore' => $existing['name'],
                    ]);
                } else {
                    echo json_encode(['valid' => true]);
                }
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'delete_store':
            // Guard: deleting a store removes its seed phrase = irrecoverable funds.
            // Refuse while it still holds ecash unless the operator explicitly confirms.
            // See FABLE-CASHUPAYSERVER-AUDIT (A3).
            $storeId = (string)($_POST['store_id'] ?? '');
            $confirmLoss = isset($_POST['confirm_fund_loss']) && $_POST['confirm_fund_loss'] === '1';
            // Checks and delete under the store's funds lock, so a withdrawal cannot start
            // in between and leave a journal behind for a store that no longer exists (UX-F7).
            $fundsLock = cashupay_acquire_lock('funds_' . $storeId);
            if (!$fundsLock) {
                http_response_code(409);
                echo json_encode([
                    'error' => 'store_busy',
                    'message' => 'A withdrawal or export for this store is running. Try again in a minute.',
                ]);
                break;
            }
            try {
                $balance = 0;
                try {
                    $balance = Config::isStoreConfigured($storeId) ? Invoice::getBalance($storeId) : 0;
                } catch (Throwable $e) {
                    http_response_code(409);
                    echo json_encode([
                        'error' => 'balance_unavailable',
                        'message' => 'Cannot verify this store wallet safely; refusing to delete it.'
                    ]);
                    break;
                }
                // Spendable balance is not the whole story. A zero-balance store can still
                // own a paid-but-unminted quote, an in-flight melt or swap, exported tokens
                // nobody has redeemed, money at a backup mint in another currency, or a
                // settlement webhook that never reached the shop — and deletion cascades
                // all of it away. Confirmable the same way as the balance.
                $blockers = StoreSafety::deletionBlockers($storeId);
                if ($balance > 0 && !$confirmLoss) {
                    // The one confirmation also accepts the blockers, so list them here
                    // too: otherwise a second currency's money is never mentioned.
                    http_response_code(409);
                    echo json_encode([
                        'error' => 'store_has_balance',
                        'balance' => $balance,
                        'blockers' => $blockers,
                        'message' => 'This store still holds funds. Withdraw first, or confirm you have backed up the seed phrase and accept losing these funds.'
                    ]);
                    break;
                }
                if (!empty($blockers) && !$confirmLoss) {
                    http_response_code(409);
                    echo json_encode([
                        'error' => 'store_has_unresolved_state',
                        'blockers' => $blockers,
                        'message' => 'This store has unresolved work: ' . implode('; ', $blockers)
                            . '. Let it settle first, or confirm you accept losing it.'
                    ]);
                    break;
                }
                if ($confirmLoss && ($balance > 0 || !empty($blockers))) {
                    error_log("CashuPayServer: store {$storeId} deleted from the dashboard despite: balance {$balance}"
                        . (empty($blockers) ? '' : '; ' . implode('; ', $blockers)));
                }

                Config::deleteStore($storeId);
                echo json_encode(['success' => true]);
            } finally {
                cashupay_release_lock($fundsLock);
            }
            break;

        case 'create_api_key':
            try {
                $storeId = (string)($_POST['store_id'] ?? '');
                $label = (string)($_POST['label'] ?? 'API Key');
                $apiKey = Auth::createApiKey($storeId, $label, ($_POST['access'] ?? '') === 'payments'
                    ? Auth::PAYMENT_ONLY_KEY_PERMISSIONS
                    : Auth::SHOP_KEY_PERMISSIONS);
                echo json_encode($apiKey);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'delete_api_key':
            // A refusal (e.g. the dashboard's own key) is a message, not a PHP fatal.
            try {
                Auth::deleteApiKey((string)($_POST['key_id'] ?? ''));
                echo json_encode(['success' => true]);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'check_proofs_spent':
            // Check if specific proofs have been spent (for detecting token claims)
            try {
                $storeId = $_POST['store_id'] ?? '';
                $secretsRaw = $_POST['secrets'] ?? '[]';
                $secrets = json_decode($secretsRaw, true);
                if ($secrets === null && json_last_error() !== JSON_ERROR_NONE) {
                    // JSON parse failed - likely WordPress magic quotes escaping
                    $secrets = json_decode(stripslashes($secretsRaw), true);
                }

                if (empty($storeId)) {
                    throw new Exception('Store ID required');
                }
                $secrets = is_array($secrets)
                    ? array_values(array_unique(array_filter($secrets, fn($x) => is_string($x) && $x !== '')))
                    : [];
                if (empty($secrets)) {
                    echo json_encode(['spent' => false]);
                    break;
                }

                // The token may have come from a backup mint: ask the mint its transfer row
                // names (or, without one, the mint whose wallet holds these proofs). This
                // used to ask the primary, which answers "unspent" for proofs it never
                // issued, so a claimed backup-mint token was never noticed.
                $row = Transfer::findPendingBySecrets($storeId, $secrets);
                [$rowMint, $rowUnit] = $row ? cashupay_transfer_account($row) : [null, null];
                $states = Invoice::checkProofStatesBySecrets($storeId, $secrets, $rowMint, $rowUnit);
                if (count($states) !== count($secrets)) {
                    throw new Exception('Mint returned an incomplete proof state response');
                }

                // "All spent" is a claim that the recipient redeemed the token, so it must
                // be proved, not assumed.
                $allSpent = true;
                foreach ($secrets as $secret) {
                    if (($states[$secret] ?? '') !== ProofState::SPENT) {
                        $allSpent = false;
                        break;
                    }
                }

                if ($allSpent) {
                    Invoice::markProofsSpent($storeId, $secrets, $rowMint, $rowUnit);
                    cashupay_settle_redeemed_transfer($storeId, $secrets);
                }

                echo json_encode(['spent' => $allSpent, 'source' => 'mint']);
            } catch (Throwable $e) {
                error_log("CashuPayServer: check_proofs_spent error: " . $e->getMessage());
                echo json_encode(['spent' => false, 'error' => $e->getMessage()]);
            }
            break;

        case 'get_withdrawal_estimate':
            // Get mint's actual cost for a Lightning withdrawal (to handle exchange rate differences)
            try {
                $storeId = $_POST['store_id'] ?? '';
                $destination = $_POST['destination'] ?? '';
                $amountSats = (int)($_POST['amount_sats'] ?? 0);

                if (empty($storeId) || !Config::isStoreConfigured($storeId)) {
                    throw new Exception('Store not configured');
                }
                if (empty($destination)) {
                    throw new Exception('Destination required');
                }
                if ($amountSats < 1) {
                    throw new Exception('Amount required');
                }

                $mintUnit = Config::getStoreMintUnit($storeId);
                $isFiatMint = !in_array(strtolower($mintUnit), ['sat', 'sats', 'msat']);

                // Check if it's a BOLT-11 invoice or Lightning address
                $isBolt11 = LightningAddress::isBolt11Invoice($destination);
                $isLightningAddress = !$isBolt11 && strpos($destination, '@') !== false;

                if (!$isBolt11 && !$isLightningAddress) {
                    throw new Exception('Invalid destination');
                }

                // Get invoice for the amount
                if ($isBolt11) {
                    // For BOLT-11, the invoice's own amount (parsed locally) wins
                    $invoiceSats = \Cashu\Bolt11::amountSats($destination);
                    if ($invoiceSats > 0) {
                        $amountSats = $invoiceSats;
                    }
                    $bolt11 = $destination;
                } else {
                    // Get invoice from Lightning address
                    $bolt11 = \Cashu\LightningAddress::getInvoice($destination, $amountSats, null);
                }

                // Price it at the mint that will pay it (a backup when the primary is
                // down or short), and judge it against that mint's balance alone.
                $priced = LightningAddress::quotePayingAccount($storeId, $bolt11);
                if ($priced['quote'] === null) {
                    error_log('CashuPayServer: withdrawal estimate failed: ' . ($priced['error'] ?? 'no wallet'));
                    throw new Exception('Your mint could not be reached to price this withdrawal. Try again in a few minutes.');
                }
                $meltQuote = $priced['quote'];
                $balance = (int)$priced['account']['balance'];

                $costMintUnit = $meltQuote->amount;
                $feeReserve = $meltQuote->feeReserve;
                $totalCost = $costMintUnit + $feeReserve;
                $canAfford = $balance >= $totalCost;

                // Calculate max SAT that user can afford at mint's rate
                $maxAffordableSats = 0;
                if ($isFiatMint && $costMintUnit > 0) {
                    // Rate: sats per mint unit
                    $ratePerMintUnit = $amountSats / $costMintUnit;
                    // How many mint units available after fee reserve?
                    // Need to account for fee reserve scaling with amount
                    // Approximate: use same fee percentage
                    $feePercent = ($feeReserve / $costMintUnit) * 100;
                    $availableForMelt = $balance / (1 + $feePercent / 100);
                    $maxAffordableSats = (int)floor($availableForMelt * $ratePerMintUnit);
                }

                echo json_encode([
                    'success' => true,
                    'amountSats' => $amountSats,
                    'costMintUnit' => $costMintUnit,
                    'feeReserve' => $feeReserve,
                    'totalCost' => $totalCost,
                    'balance' => $balance,
                    'canAfford' => $canAfford,
                    'maxAffordableSats' => $maxAffordableSats,
                    'mintUnit' => cashupay_display_unit($mintUnit),
                    'isFiatMint' => $isFiatMint,
                ]);
            } catch (Throwable $e) {
                echo json_encode([
                    'success' => false,
                    'error' => $e->getMessage()
                ]);
            }
            break;

        case 'save_auto_melt':
            try {
                $storeId = $_POST['store_id'] ?? '';
                $address = $_POST['address'] ?? '';
                $enabled = ($_POST['enabled'] ?? '0') === '1' ? 1 : 0;
                $threshold = (int)($_POST['threshold'] ?? 2000);

                if (empty($storeId)) {
                    throw new Exception('Store ID required');
                }

                // Validate Lightning address format if provided
                if (!empty($address) && !preg_match('/^[a-zA-Z0-9._-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', $address)) {
                    throw new Exception('Invalid Lightning address format');
                }
                if ($threshold < 1) {
                    // A zero or negative threshold made the automatic withdrawal fire on
                    // any balance above zero instead of the amount the operator chose.
                    throw new Exception('Enter a withdrawal amount of at least 1.');
                }
                if ($enabled === 1 && $address === '') {
                    throw new Exception('Enter a Lightning address before switching automatic withdrawals on.');
                }
                // Ask the address before saving it: a typo used to surface only when an
                // automatic withdrawal failed, days later (R2/A10).
                $checkMessage = null;
                if ($enabled === 1) {
                    $unit = strtolower(Config::getStoreMintUnit($storeId));
                    $check = LightningAddress::checkPayoutAddress($address,
                        in_array($unit, ['sat', 'sats'], true) ? $threshold : null);
                    if (!$check['ok']) {
                        throw new Exception($check['message']);
                    }
                    $checkMessage = $check['message'];
                }

                Database::update('stores', [
                    'auto_melt_enabled' => $enabled,
                    'auto_melt_address' => $address ?: null,
                    'auto_melt_threshold' => $threshold
                ], 'id = ?', [$storeId]);

                echo json_encode(['success' => true, 'message' => $checkMessage]);
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'manual_melt':
            // Serialize withdrawals per store so a double-submit can't pay twice (A4).
            $meltStoreId = $_POST['store_id'] ?? '';
            $meltLock = $meltStoreId ? cashupay_acquire_lock('funds_' . $meltStoreId) : null;
            if ($meltStoreId && !$meltLock) {
                http_response_code(409);
                echo json_encode(['error' => 'A withdrawal is already in progress for this store. Please wait and check your balance before retrying.']);
                break;
            }
            // A Lightning melt can exceed shared-hosting time limits; keep it alive.
            @set_time_limit(0);
            try {
                $storeId = $_POST['store_id'] ?? '';
                $destination = $_POST['address'] ?? '';
                $amount = (int)($_POST['amount'] ?? 0);
                $donate = isset($_POST['donate']) && $_POST['donate'] === '1';
                // For ALL Lightning destinations with fiat mints, amount is in SATS (from frontend)
                $amountIsSats = isset($_POST['amount_is_sats']) && $_POST['amount_is_sats'] === '1';

                if (empty($storeId)) {
                    throw new Exception('Store ID required');
                }
                if (!Config::isStoreConfigured($storeId)) {
                    throw new Exception('Store not configured');
                }
                if (empty($destination)) {
                    throw new Exception('Destination (Lightning address or BOLT-11 invoice) required');
                }

                $isBolt11 = LightningAddress::isBolt11Invoice($destination);
                $isLightningAddress = !$isBolt11 && strpos($destination, '@') !== false;
                $isLightningDestination = $isBolt11 || $isLightningAddress;
                $mintUnit = Config::getStoreMintUnit($storeId);
                $isFiatMint = !in_array(strtolower($mintUnit), ['sat', 'sats', 'msat']);

                // For BOLT-11 with encoded amount, get the sat amount from the invoice
                // This overrides the frontend amount since the invoice has a fixed amount
                if ($isBolt11) {
                    // Parsed locally: asking a mint here only to read the amount cost a
                    // network timeout per withdrawal whenever the primary was down.
                    $invoiceSats = \Cashu\Bolt11::amountSats($destination);
                    if ($invoiceSats > 0) {
                        // Use the invoice's encoded amount in SATS
                        $amount = $invoiceSats;
                        $amountIsSats = true; // Bolt11 encoded amount is in sats
                    }
                }

                if ($amount < 1) {
                    throw new Exception('Amount required');
                }

                if (!$isLightningDestination) {
                    throw new Exception('Enter a Lightning address (name@domain) or a Lightning invoice.');
                }
                // Lightning works in sats: the field is labelled SAT for every non-sat
                // mint, msat included (sending msat as sats paid 1000x).
                if (strtolower($mintUnit) === 'msat' || $isFiatMint) {
                    $amountIsSats = true;
                }
                $amountSats = $amountIsSats
                    ? $amount
                    : LightningAddress::mintAmountToSats($storeId, $amount, $mintUnit);
                if ($amountSats < 1) {
                    throw new Exception('The amount to send is too small.');
                }

                // Refuse before fetching an invoice while an earlier withdrawal is open.
                LightningAddress::assertNoPendingWithdrawal($storeId);

                $bolt11 = $isBolt11
                    ? $destination
                    : LightningAddress::getInvoice($destination, $amountSats, 'CashuPayServer withdrawal');

                // One payment is paid from one mint: the first of the store's mints, the
                // primary preferred, that answers and can cover the price (a backup that
                // took payments while the primary was down, if the primary cannot).
                $priced = LightningAddress::quotePayingAccount($storeId, $bolt11);
                $account = $priced['account'];
                $result = LightningAddress::meltToBolt11(
                    $storeId,
                    $bolt11,
                    null,
                    $account ? ['mint_url' => $account['mint_url'], 'unit' => $account['unit']] : null,
                    $account ? $priced['quote'] : null
                );

                // The donation comes only after the payment went out, from what the same
                // account holds now. Taking it first cost the merchant a donation on
                // every failed attempt, and retries donated again.
                $donationAmount = 0;
                $donationSuccess = false;
                if ($donate && !empty($result['success']) && defined('CASHUPAY_DONATION_PERCENT')) {
                    $donationAmount = Donation::calculateAmount((int)($result['amountPaid'] ?? 0));
                    if ($donationAmount > 0) {
                        $donationResult = Donation::sendToDonationSink(
                            $storeId,
                            $donationAmount,
                            $account ? ['mint_url' => $account['mint_url'], 'unit' => $account['unit']] : null
                        );
                        $donationSuccess = !empty($donationResult['success']);
                        if (!$donationSuccess) {
                            error_log("Donation failed: " . ($donationResult['error'] ?? 'unknown'));
                            $donationAmount = 0;
                        }
                    }
                }

                // The withdrawal's ledger row is opened before the melt and settled by
                // LightningAddress::executeMelt(); the donation records its own.

                // Include donation info in response
                $result['donated'] = $donationAmount;
                $result['donationSuccess'] = $donationSuccess;
                if ($donationSuccess) {
                    $result['donationMessage'] = 'Thank you for supporting CashuPayServer!';
                }

                echo json_encode($result);
            } catch (Throwable $e) {
                // If melt failed due to "already spent", sync proof states.
                // Prefer the standardized numeric code; message match is the
                // fallback for mints that predate error_codes.md.
                if (($e instanceof \Cashu\CashuProtocolException
                        && $e->getCode() === \Cashu\CashuProtocolException::PROOFS_ALREADY_SPENT) ||
                    stripos($e->getMessage(), 'already spent') !== false ||
                    stripos($e->getMessage(), 'proof already spent') !== false) {
                    try {
                        $wallet = Invoice::getWalletInstance($storeId);
                        $wallet->syncProofStates();
                        http_response_code(400);
                        echo json_encode([
                            'error' => 'Part of this balance had already been spent, so the payment did not go out. Your balance has been corrected; please try again.',
                            'sync' => true
                        ]);
                        break;
                    } catch (Exception $syncError) {
                        // Sync failed, fall through to generic error
                    }
                }
                http_response_code(400);
                $errorMsg = ($e instanceof \Cashu\CashuProtocolException)
                    ? 'Mint returned error: ' . $e->getMessage()
                    : $e->getMessage();
                echo json_encode(['error' => $errorMsg]);
            } finally {
                cashupay_release_lock($meltLock ?? null);
            }
            break;

        case 'get_bolt11_amount':
            try {
                $bolt11 = $_POST['bolt11'] ?? '';
                $storeId = $_POST['store_id'] ?? '';

                if (empty($bolt11) || !LightningAddress::isBolt11Invoice($bolt11)) {
                    echo json_encode(['hasAmount' => false, 'amountSats' => null, 'feeEstimate' => null]);
                    break;
                }

                // Use store-specific wallet if store_id is provided
                $info = LightningAddress::getBolt11Amount($bolt11, $storeId ?: null);

                if ($info === null) {
                    echo json_encode(['hasAmount' => false, 'amountSats' => null, 'feeEstimate' => null]);
                } else {
                    // The invoice amount is encoded in SATS - this is what Lightning invoices use
                    // The melt quote 'amount' is in the mint's unit, but the invoice itself is in sats
                    // We return amountSats which is the sat amount from the invoice
                    echo json_encode([
                        'hasAmount' => $info['amountSats'] > 0,
                        'amountSats' => $info['amountSats'],
                        'amountMintUnit' => $info['amountMintUnit'] ?? null,
                        'feeEstimate' => $info['feeReserve'],
                        'meltError' => $info['meltError'] ?? null
                    ]);
                }
            } catch (Exception $e) {
                echo json_encode(['hasAmount' => false, 'amountSats' => null, 'feeEstimate' => null, 'error' => $e->getMessage()]);
            }
            break;

        case 'get_balance_in_sats':
            // Get store balance converted to satoshis (for fiat mints)
            try {
                $storeId = $_POST['store_id'] ?? '';
                if (empty($storeId)) {
                    throw new Exception('Store ID required');
                }

                $store = Config::getStore($storeId);
                if (!$store) {
                    throw new Exception('Store not found');
                }

                require_once __DIR__ . '/includes/rates.php';

                $balance = Invoice::getBalance($storeId);
                $mintUnit = strtolower($store['mint_unit'] ?? 'sat');

                if (in_array($mintUnit, ['sat', 'sats', 'msat'])) {
                    // Already in sats (or close)
                    $balanceInSats = $mintUnit === 'msat' ? intdiv($balance, 1000) : $balance;
                } else {
                    // Fiat mint - convert to sats
                    $balanceInSats = ExchangeRates::convertMintUnitToSats(
                        $balance,
                        $mintUnit,
                        $store['price_provider_primary'] ?? null,
                        $store['price_provider_secondary'] ?? null
                    );
                }

                echo json_encode([
                    'balanceMintUnit' => $balance,
                    'balanceSats' => $balanceInSats,
                    'mintUnit' => $mintUnit,
                ]);
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'export_token':
            // OFFLINE-FIRST EXPORT: Minimize mint contact, maximize reliability
            //
            // Flow:
            // 1. Get proofs from local storage
            // 2. Try greedy selection (no mint needed if exact change available)
            // 3. If no exact change, try mint swap (if reachable)
            // 4. If mint unreachable, ask user to confirm larger amount
            // 5. Process donation (sink may be reachable even if mint is not)
            // 6. Serialize and return token
            // A swap during export contacts the mint and can be slow; keep the request alive.
            @set_time_limit(0);
            $exportLock = null;
            $exportTransferId = null;
            try {
                require_once __DIR__ . '/cashu-wallet-php/CashuWallet.php';

                $storeId = $_POST['store_id'] ?? '';
                $amount = (int)($_POST['amount'] ?? 0);
                $donate = isset($_POST['donate']) && $_POST['donate'] === '1';
                $forceAmount = isset($_POST['force_amount']) ? (int)$_POST['force_amount'] : null;

                if (empty($storeId)) {
                    throw new Exception('Store ID required');
                }
                if (!Config::isStoreConfigured($storeId)) {
                    throw new Exception('Store not configured');
                }
                if ($amount < 1) {
                    throw new Exception('Amount required');
                }

                // Exports move funds, so they take the same per-store lock as withdrawals.
                // Two tabs otherwise both run the offline selector and hand out overlapping
                // proofs before either marks them.
                $exportLock = cashupay_acquire_lock('funds_' . $storeId);
                if (!$exportLock) {
                    throw new Exception('Another outgoing operation is in progress for this store. Try again in a moment.');
                }

                // Reconcile proofs handed out earlier (marks redeemed ones SPENT).
                Invoice::checkPendingProofs($storeId);

                // 1. Get proofs from local storage (offline-first). A token carries
                // ecash from one mint, so pick the one account (primary, or a backup that
                // collected payments while the primary was down) that can cover it.
                $account = Invoice::getFundsAccount($storeId, $amount);
                if ($account === null) {
                    throw new Exception('Store not configured');
                }
                $proofs = Invoice::getUnspentProofs($storeId, $account['mint_url'], $account['unit']);
                $balance = \Cashu\Wallet::sumProofs($proofs);

                if ($balance < $amount) {
                    $mintUnit = $account['unit'];
                    $total = Invoice::getBalance($storeId);
                    throw new Exception($total > $balance
                        ? "Your balance is spread over more than one mint, and one token can only come from one of them. The most you can export at once is {$balance} {$mintUnit}."
                        : "Insufficient balance. Have: {$balance} {$mintUnit}, Need: {$amount} {$mintUnit}");
                }

                // 2. Calculate donation if enabled
                $donationAmount = 0;
                if ($donate && defined('CASHUPAY_DONATION_PERCENT')) {
                    $donationAmount = Donation::calculateAmount($amount);
                }

                // 3. Try greedy selection first (no mint needed if exact change available)
                $selected = \Cashu\Wallet::selectProofs($proofs, $amount);
                $selectedSum = \Cashu\Wallet::sumProofs($selected);
                $hasExactChange = ($selectedSum === $amount);

                // Track state
                $sendProofs = null;
                $mintUsed = false;
                $mintReachable = true;
                $donationSuccess = false;
                $wallet = null;

                // 4. If no exact change, try mint swap
                if (!$hasExactChange) {
                    try {
                        $wallet = Invoice::getWalletForStore($storeId, $account['mint_url'], $account['unit']);

                        // Check proof states at mint first (filter out spent/pending)
                        if (!empty($proofs)) {
                            $states = $wallet->checkProofState($proofs);
                            $validProofs = [];
                            $spentSecrets = [];

                            foreach ($states as $i => $state) {
                                // A missing state is not "unspent": only offer what the
                                // mint explicitly says is still spendable.
                                $mintState = strtoupper((string)($state['state'] ?? ''));
                                if ($mintState === ProofState::SPENT) {
                                    $spentSecrets[] = $proofs[$i]->secret;
                                } elseif ($mintState === ProofState::UNSPENT) {
                                    $validProofs[] = $proofs[$i];
                                }
                                // Skip PENDING proofs
                            }

                            if (!empty($spentSecrets)) {
                                Invoice::markProofsSpent($storeId, $spentSecrets, $account['mint_url'], $account['unit']);
                            }
                            $proofs = $validProofs;
                            $balance = \Cashu\Wallet::sumProofs($proofs);
                        }

                        // Swap only what this export needs. Passing the whole balance
                        // charged input fees on every proof, reserved all of them for the
                        // duration (failing a concurrent auto-melt), and left the entire
                        // balance in a pending swap if the response was lost.
                        // A donation worth less than the mint charges to cash it in
                        // would never arrive; keep that money with the merchant.
                        if ($donationAmount > 0 && Donation::isDust($donationAmount, $wallet->getInputFeePpk())) {
                            $donationAmount = 0;
                        }
                        $target = $amount + $donationAmount;
                        try {
                            $proofs = $wallet->selectProofsWithFees($proofs, $target);
                        } catch (\Cashu\InsufficientBalanceException $ie) {
                            // Keep the full set; the balance checks below report properly.
                        }
                        $balance = \Cashu\Wallet::sumProofs($proofs);
                        $fee = $wallet->calculateFee($proofs);

                        // Try optimized single swap (export + donation + keep)
                        if ($donationAmount > 0 && $balance >= $amount + $donationAmount + $fee) {
                            $keepAmount = $balance - $amount - $donationAmount - $fee;

                            $exportAmounts = $wallet->splitForKeyset($amount);
                            $donationAmounts = $wallet->splitForKeyset($donationAmount);
                            $keepAmounts = $wallet->splitForKeyset($keepAmount);
                            $allAmounts = array_merge($exportAmounts, $donationAmounts, $keepAmounts);

                            $newProofs = $wallet->swap($proofs, $allAmounts);

                            // Separate proofs into categories
                            $donationProofs = [];
                            $remainingExportAmounts = $exportAmounts;
                            $remainingDonationAmounts = $donationAmounts;

                            foreach ($newProofs as $proof) {
                                $key = array_search($proof->amount, $remainingExportAmounts);
                                if ($key !== false) {
                                    $sendProofs[] = $proof;
                                    unset($remainingExportAmounts[$key]);
                                    $remainingExportAmounts = array_values($remainingExportAmounts);
                                    continue;
                                }

                                $key = array_search($proof->amount, $remainingDonationAmounts);
                                if ($key !== false) {
                                    $donationProofs[] = $proof;
                                    unset($remainingDonationAmounts[$key]);
                                    $remainingDonationAmounts = array_values($remainingDonationAmounts);
                                }
                                // Rest goes to keep (already in storage from swap)
                            }

                            // Send donation. The proofs are reserved and the token stored
                            // before the POST, so a lost response leaves something to
                            // retry instead of a token nobody has any more.
                            if (!empty($donationProofs)) {
                              $donationTransferId = null;
                              try {
                                $donationToken = $wallet->serializeToken($donationProofs);
                                $donationSecrets = array_map(fn($p) => $p->secret, $donationProofs);
                                $donationTransferId = Transfer::open(
                                    $storeId,
                                    Transfer::TYPE_DONATION,
                                    \Cashu\Wallet::sumProofs($donationProofs),
                                    $wallet->getUnit(),
                                    Donation::sinkDescription(),
                                    implode(',', $donationSecrets),
                                    'Donation with token export',
                                    $donationToken,
                                    $account['mint_url']
                                );
                                Invoice::markProofsExported($storeId, $donationSecrets);
                                if (Donation::postTokenToSink($donationToken)) {
                                    Transfer::complete($donationTransferId, \Cashu\Wallet::sumProofs($donationProofs));
                                    Invoice::markProofsSpent($storeId, $donationSecrets, $account['mint_url'], $account['unit']);
                                    $donationSuccess = true;
                                }
                              } catch (Throwable $de) {
                                // The donation could not be recorded or reserved: its
                                // proofs simply stay in the balance. The export goes on.
                                error_log("CashuPayServer: export donation skipped: " . $de->getMessage());
                                if ($donationTransferId !== null) {
                                    Transfer::fail($donationTransferId, $de->getMessage());
                                }
                                $donationAmount = 0;
                              }
                            }

                            $mintUsed = true;
                        } elseif ($balance >= $amount + $fee) {
                            // Simple split (no donation or insufficient for donation)
                            $result = $wallet->split($proofs, $amount);
                            $sendProofs = $result['send'];
                            $mintUsed = true;
                            $donationAmount = 0; // Reset since we couldn't include it
                        } else {
                            $mintUnit = $wallet->getUnit();
                            throw new Exception("Insufficient balance. Have: {$balance} {$mintUnit}, Need: " . ($amount + $fee) . " {$mintUnit}");
                        }

                    } catch (Exception $e) {
                        // Check if mint is unreachable
                        if (Invoice::isMintUnreachable($e)) {
                            $mintReachable = false;
                            // Continue with greedy selection below
                        } elseif (($e instanceof \Cashu\CashuProtocolException
                                      && $e->getCode() === \Cashu\CashuProtocolException::PROOFS_ALREADY_SPENT) ||
                                  stripos($e->getMessage(), 'already spent') !== false ||
                                  stripos($e->getMessage(), 'proof already spent') !== false) {
                            // Sync proof states and ask user to retry
                            if ($wallet) {
                                try { $wallet->syncProofStates(); } catch (Exception $se) {}
                            }
                            http_response_code(400);
                            echo json_encode([
                                'error' => 'Part of this balance had already been spent, so the payment did not go out. Your balance has been corrected; please try again.',
                                'sync' => true
                            ]);
                            break;
                        } else {
                            throw $e; // Re-throw other errors
                        }
                    }
                }

                // 5. If mint not used (exact change locally OR mint unreachable), use greedy selection
                if (!$mintUsed) {
                    // Re-select in case proofs changed during state check
                    $selected = \Cashu\Wallet::selectProofs($proofs, $amount);
                    $selectedSum = \Cashu\Wallet::sumProofs($selected);

                    // Ask user to confirm if amount differs and mint is unreachable
                    if ($selectedSum !== $amount && $forceAmount !== $selectedSum) {
                        $message = $mintReachable
                            ? "Exact change unavailable. Export {$selectedSum} instead of {$amount}?"
                            : "Mint unreachable. Exact change unavailable. Export {$selectedSum} instead of {$amount}?";

                        echo json_encode([
                            'error' => 'change_needed',
                            'requested' => $amount,
                            'available' => $selectedSum,
                            'mintUnreachable' => !$mintReachable,
                            'message' => $message
                        ]);
                        break;
                    }

                    $sendProofs = $selected;
                    $amount = $selectedSum; // Update to actual amount

                    // Still try donation even when offline (sink may be reachable).
                    // Without a swap we can only send whole proofs, so the selection has
                    // to match the authorized amount exactly: the old `>=` test happily
                    // sent a 32-sat proof for a 1-sat donation.
                    if ($donationAmount > 0) {
                        $remainingProofs = array_values(array_filter(
                            $proofs,
                            fn($p) => !in_array($p, $selected, true)
                        ));
                        $donationSelected = Donation::selectExact($remainingProofs, $donationAmount);

                        if ($donationSelected === null) {
                            $donationAmount = 0; // No exact change offline; skip rather than overpay.
                        } else {
                            $donationTransferId = null;
                            try {
                                $mintUrl = $account['mint_url'];
                                $mintUnit = $account['unit'];

                                $donationToken = \Cashu\TokenSerializer::serializeV4($mintUrl, $donationSelected, $mintUnit);
                                $donationSecrets = array_map(fn($p) => $p->secret, $donationSelected);

                                // Record and reserve before disclosure: the proofs must not
                                // stay spendable once the sink may have them, and a lost
                                // response must leave a token we can retry or reclaim.
                                $donationTransferId = Transfer::open(
                                    $storeId,
                                    Transfer::TYPE_DONATION,
                                    $donationAmount,
                                    $mintUnit,
                                    Donation::sinkDescription(),
                                    implode(',', $donationSecrets),
                                    'Donation with token export',
                                    $donationToken,
                                    $account['mint_url']
                                );
                                Invoice::markProofsExported($storeId, $donationSecrets);

                                if (Donation::postTokenToSink($donationToken)) {
                                    Transfer::complete($donationTransferId, $donationAmount);
                                    Invoice::markProofsSpent($storeId, $donationSecrets, $account['mint_url'], $account['unit']);
                                    $donationSuccess = true;
                                }
                                // A failed post leaves the transfer pending with its token;
                                // cron retries it rather than losing the only copy.
                            } catch (Throwable $de) {
                                error_log("CashuPayServer: Offline donation failed: " . $de->getMessage());
                                if ($donationTransferId !== null) {
                                    Transfer::fail($donationTransferId, $de->getMessage());
                                }
                                $donationAmount = 0;
                            }
                        }
                    }
                }

                // 6. Serialize and return token
                if (empty($sendProofs)) {
                    throw new Exception("Export failed: no proofs available");
                }

                // The token names the mint its proofs came from.
                $mintUrl = $account['mint_url'];
                $mintUnit = $account['unit'];

                // Use wallet serialization if available, otherwise manual
                if ($wallet && $mintUsed) {
                    $token = $wallet->serializeToken($sendProofs);
                } else {
                    // Offline serialization - detect V4 vs V3 format
                    $useV4 = true;
                    foreach ($sendProofs as $proof) {
                        if (!\Cashu\TokenSerializer::isHexKeysetId($proof->id)) {
                            $useV4 = false;
                            break;
                        }
                    }
                    $token = $useV4
                        ? \Cashu\TokenSerializer::serializeV4($mintUrl, $sendProofs, $mintUnit)
                        : \Cashu\TokenSerializer::serializeV3($mintUrl, $sendProofs, $mintUnit);
                }

                // Persist the export before disclosing the token, and park its proofs in
                // EXPORTED so nothing — not a later export, not cron, not a withdrawal —
                // hands the same bearer proofs to someone else.
                $sentSecrets = array_map(fn($p) => $p->secret, $sendProofs);
                $exportedAmount = \Cashu\Wallet::sumProofs($sendProofs);
                $exportTransferId = Transfer::open(
                    $storeId,
                    Transfer::TYPE_TOKEN_EXPORT,
                    $exportedAmount,
                    $mintUnit,
                    null,
                    implode(',', $sentSecrets),
                    'Cashu token',
                    $token,
                    $account['mint_url']
                );
                Invoice::markProofsExported($storeId, $sentSecrets);

                $response = [
                    'token' => $token,
                    'amount' => $exportedAmount,
                    'secrets' => $sentSecrets,
                    'transferId' => $exportTransferId,
                ];

                if (!$mintUsed) {
                    $response['offlineExport'] = true;
                }
                if (!$mintReachable) {
                    $response['mintUnreachable'] = true;
                }
                if ($donationSuccess && $donationAmount > 0) {
                    $response['donated'] = $donationAmount;
                    $response['donationSuccess'] = true;
                    if ($mintUsed) {
                        $response['feeSaved'] = true;
                    }
                }

                echo json_encode($response);

            } catch (Throwable $e) {
                if (Database::getInstance()->inTransaction()) {
                    Database::rollback();
                }
                Transfer::fail($exportTransferId, $e->getMessage());
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            } finally {
                cashupay_release_lock($exportLock);
            }
            break;

        case 'get_backup_mints':
            $storeId = $_GET['store_id'] ?? $_POST['store_id'] ?? null;
            if (!$storeId) {
                http_response_code(400);
                echo json_encode(['error' => 'Store ID required']);
                break;
            }
            echo json_encode(Config::getStoreBackupMints($storeId));
            break;

        case 'add_backup_mint':
            try {
                $storeId = $_POST['store_id'] ?? '';
                $mintUrl = $_POST['mint_url'] ?? '';
                $priority = (int)($_POST['priority'] ?? 100);

                if (empty($storeId)) {
                    throw new Exception('Store ID required');
                }
                if (empty($mintUrl)) {
                    throw new Exception('Mint URL required');
                }
                $backupStore = Config::getStore($storeId);
                if (!$backupStore) {
                    throw new Exception('Store not found');
                }
                // A backup takes payments in the store's own currency: checkout only ever
                // fails over to backups of that unit, so any other unit is never used.
                $unit = strtolower((string)($backupStore['mint_unit'] ?? 'sat'));
                $mintUrl = MintHelpers::assertSafeMintUrl((string)$mintUrl);

                $primaryUrl = (string)($backupStore['mint_url'] ?? '');
                if ($primaryUrl !== ''
                    && Config::normalizeMintUrl($mintUrl, $primaryUrl) === rtrim($primaryUrl, '/')) {
                    throw new Exception('This is already your store\'s main mint. A backup has to be a different mint.');
                }

                // Test connection first
                $test = Config::testMintConnection($mintUrl);
                if (!$test['success']) {
                    throw new Exception('Cannot connect to mint: ' . $test['error']);
                }

                // A mint that cannot take payments in the store's currency would be
                // accepted here and then fail every checkout the day the main mint is down.
                try {
                    $mintUnits = array_map('strtolower', array_map('strval', array_keys(\Cashu\Wallet::getSupportedUnits($mintUrl))));
                } catch (Throwable $e) {
                    error_log('CashuPayServer: backup mint unit check failed: ' . $e->getMessage());
                    throw new Exception('Could not reach the mint. Check the address, or try again in a few minutes.');
                }
                if (!in_array($unit, $mintUnits, true)) {
                    $label = strtoupper(cashupay_display_unit($unit));
                    throw new Exception(
                        "This mint does not accept payments in {$label}, the currency your store uses, "
                        . "so it could not take over when your main mint is down. Choose a mint that supports {$label}."
                    );
                }
                // Same rule as a main mint: no test mint, no keysets-v3-only mint.
                MintHelpers::assertMintUsable($mintUrl, $unit);

                $id = Config::addStoreBackupMint($storeId, $mintUrl, $unit, $priority);
                $backupWarning = null;
                try {
                    $recovery = Invoice::advanceStoreRecovery($storeId, 10.0, $mintUrl, $unit);
                    if ($recovery['error'] !== null) {
                        throw new Exception($recovery['error']);
                    }
                    if (!$recovery['ready']) {
                        $backupWarning = RECOVERY_IN_PROGRESS_MESSAGE;
                    }
                } catch (Throwable $e) {
                    Config::updateStoreBackupMint($id, ['enabled' => 0]);
                    throw new Exception(
                        'Backup mint was saved but disabled because recovery did not finish. ' .
                        'Enable it to retry recovery: ' . $e->getMessage()
                    );
                }
                echo json_encode([
                    'success' => true,
                    'id' => $id,
                    'mint_info' => $test['info'],
                ] + ($backupWarning !== null ? ['warning' => $backupWarning] : []));
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'update_backup_mint':
            try {
                $id = (int)($_POST['id'] ?? 0);
                $enabled = isset($_POST['enabled']) ? (int)$_POST['enabled'] : null;
                $priority = isset($_POST['priority']) ? (int)$_POST['priority'] : null;

                $data = [];
                if ($enabled !== null) $data['enabled'] = $enabled;
                if ($priority !== null) $data['priority'] = $priority;

                if ($enabled === 1) {
                    $mint = Database::fetchOne(
                        'SELECT store_id, mint_url, unit FROM store_mints WHERE id = ?',
                        [$id]
                    );
                    if (!$mint) {
                        throw new Exception('Backup mint not found');
                    }
                    MintHelpers::assertMintUsable((string)$mint['mint_url'], (string)$mint['unit']);
                    $recovery = Invoice::advanceStoreRecovery(
                        $mint['store_id'],
                        10.0,
                        $mint['mint_url'],
                        $mint['unit']
                    );
                    if ($recovery['error'] !== null) {
                        throw new Exception($recovery['error']);
                    }
                }
                Config::updateStoreBackupMint($id, $data);
                echo json_encode(['success' => true]);
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'remove_backup_mint':
            try {
                $id = (int)($_POST['id'] ?? 0);

                // Hold the store's funds lock across the check and the delete, so an
                // automatic withdrawal cannot start on this account in between.
                $backupRow = Database::fetchOne('SELECT store_id FROM store_mints WHERE id = ?', [$id]);
                $fundsLock = $backupRow ? cashupay_acquire_lock('funds_' . $backupRow['store_id']) : null;
                if ($backupRow && !$fundsLock) {
                    http_response_code(409);
                    echo json_encode(['error' => 'A withdrawal or export for this store is running. Try again in a minute.']);
                    break;
                }
                try {
                    // Recovery only visits accounts a store currently lists, so removing a
                    // backup mint that still holds anything strands it: the funds stay in the
                    // database but nothing looks for them any more.
                    $held = StoreSafety::backupMintHoldings($id);
                    if ($held !== null && !empty($held['reasons'])) {
                        http_response_code(409);
                        echo json_encode([
                            'error' => 'backup_mint_not_empty',
                            'reasons' => $held['reasons'],
                            'message' => 'This backup mint still holds ' . implode(' and ', $held['reasons'])
                                . '. Removing it now would hide that from this store. Withdraw or export the money'
                                . ' first, and wait for any listed orders to clear.',
                        ]);
                        break;
                    }

                    Config::removeStoreBackupMint($id);
                    echo json_encode(['success' => true]);
                } finally {
                    cashupay_release_lock($fundsLock);
                }
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'test_mint':
            try {
                $mintUrl = $_POST['mint_url'] ?? '';
                if (empty($mintUrl)) {
                    throw new Exception('Mint URL required');
                }
                $result = Config::testMintConnection($mintUrl);
                echo json_encode($result);
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'test_mint_expiry':
            try {
                require_once __DIR__ . '/includes/mint_helpers.php';
                $mintUrl = $_POST['mint_url'] ?? '';
                $unit = $_POST['unit'] ?? 'sat';
                if (empty($mintUrl)) {
                    throw new Exception('Mint URL required');
                }
                $result = MintHelpers::testExpiry($mintUrl, $unit);
                echo json_encode($result);
            } catch (Exception $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'scan_stranded_funds':
            // Find funds stranded in wallet namespaces left behind by a past
            // mint/unit change (invisible to the normal balance/withdraw UI).
            try {
                echo json_encode(['stranded' => Invoice::scanStrandedNamespaces()]);
            } catch (Throwable $e) {
                http_response_code(500);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        case 'export_stranded_funds':
            // Serialize a stranded namespace's proofs into a claimable token. The proofs
            // are reserved as EXPORTED first, so this is the only live copy and the money
            // leaves the balance while the token circulates (MINIMAX 4.9). A lost token
            // can be shown again; mark_stranded_recovered writes it off once claimed.
            @set_time_limit(0);
            $strandedLock = null;
            try {
                $mintUrl = trim($_POST['mint_url'] ?? '');
                $unit = strtolower(trim($_POST['unit'] ?? 'sat'));
                if ($mintUrl === '') {
                    throw new Exception('Mint URL required');
                }
                if (class_exists('Security') && method_exists('Security', 'sanitizeUrl') && Security::sanitizeUrl($mintUrl) === null) {
                    throw new Exception('Mint URL must be a valid http(s) URL');
                }
                if (array_key_exists('account', $_POST)) {
                    $account = ($_POST['account'] === '') ? null : $_POST['account'];
                } else {
                    // Manual mint entry: find which account holds unspent funds.
                    $resolved = Invoice::resolveNamespaceForMint($mintUrl, $unit);
                    if (!$resolved['found']) {
                        throw new Exception('No unspent funds found for that mint and unit in local storage.');
                    }
                    $account = $resolved['account'];
                }
                $strandedLock = cashupay_acquire_lock('stranded_' . substr(hash('sha256', $mintUrl . '|' . $unit . '|' . (string)$account), 0, 16));
                if (!$strandedLock) {
                    throw new Exception('Another export of these funds is in progress. Try again in a moment.');
                }
                $result = Invoice::exportNamespaceAsToken($mintUrl, $unit, $account);
                if ($result['token'] === null) {
                    throw new Exception('No funds found in that namespace.');
                }
                // One id per export, so "mark recovered" writes off exactly the token the
                // operator is looking at — not a later export that includes a payment
                // which arrived in between (MINIMAX 4.20).
                $exportId = bin2hex(random_bytes(8));
                $_SESSION['stranded_export'][$exportId] = [
                    'wallet_id' => $result['wallet_id'],
                    'secrets' => $result['secrets'],
                    'at' => time(),
                ];
                foreach ($_SESSION['stranded_export'] as $oldId => $entry) {
                    if ($oldId !== $exportId && (int)($entry['at'] ?? 0) < time() - 86400) {
                        unset($_SESSION['stranded_export'][$oldId]);
                    }
                }
                echo json_encode([
                    'success' => true,
                    'export_id' => $exportId,
                    'token' => $result['token'],
                    'amount' => $result['amount'],
                    'count' => $result['count'],
                    'wallet_id' => $result['wallet_id'],
                    'mint_url' => $mintUrl,
                    'unit' => $unit,
                    'account' => $account,
                ]);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            } finally {
                cashupay_release_lock($strandedLock);
            }
            break;

        case 'mark_stranded_recovered':
            // After the exported token is confirmed claimed, mark the namespace's
            // proofs SPENT so it no longer shows as recoverable.
            try {
                $mintUrl = trim($_POST['mint_url'] ?? '');
                $unit = strtolower(trim($_POST['unit'] ?? 'sat'));
                $account = (array_key_exists('account', $_POST) && $_POST['account'] !== '') ? $_POST['account'] : null;
                if ($mintUrl === '') {
                    throw new Exception('Mint URL required');
                }
                $wid = \Cashu\WalletStorage::deriveWalletId(rtrim($mintUrl, '/'), $unit, $account);
                $exportId = (string)($_POST['export_id'] ?? '');
                $entry = $exportId !== '' ? ($_SESSION['stranded_export'][$exportId] ?? null) : null;
                if (!is_array($entry) || ($entry['wallet_id'] ?? '') !== $wid) {
                    throw new Exception('Create the recovery token again first, then confirm it was claimed.');
                }
                $secrets = $entry['secrets'];
                // The mint is asked whether the token was claimed (UX-F2). Writing off
                // without that answer needs its own, second confirmation.
                $confirmUnverified = ($_POST['confirm_unverified'] ?? '') === '1';
                try {
                    $n = Invoice::markNamespaceRecovered($mintUrl, $unit, $account, $secrets, $confirmUnverified);
                } catch (Exception $e) {
                    if ($e->getCode() === Invoice::STRANDED_UNVERIFIED) {
                        http_response_code(409);
                        echo json_encode([
                            'error' => 'mint_unreachable',
                            'message' => 'The mint could not be reached, so this server cannot check that the token '
                                . 'was claimed. Only write it off if your wallet shows the money arrived: if it did not, '
                                . 'the money is lost from this screen for good.',
                        ]);
                        break;
                    }
                    if ($e->getCode() === Invoice::STRANDED_NOT_CLAIMED) {
                        http_response_code(409);
                        echo json_encode(['error' => 'not_claimed', 'message' => $e->getMessage()]);
                        break;
                    }
                    throw $e;
                }
                unset($_SESSION['stranded_export'][$exportId]);
                echo json_encode(['success' => true, 'marked' => $n]);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e->getMessage()]);
            }
            break;

        default:
            http_response_code(400);
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

// Serve the SPA HTML
$baseUrl = Config::getBaseUrl();
$isWp = Urls::isWordPress();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0f0f23">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="CashuPay">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(Auth::generateCsrfToken()); ?>">
    <title>CashuPayServer Admin</title>
    <?php if (!$isWp): ?><link rel="manifest" href="manifest.json"><?php endif; ?>
    <link rel="apple-touch-icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect fill='%230f0f23' width='100' height='100' rx='20'/><text x='50' y='70' font-size='60' text-anchor='middle'>⚡</text></svg>">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --bg-primary: #0f0f23;
            --bg-secondary: #1a1a2e;
            --bg-card: rgba(255, 255, 255, 0.05);
            --bg-card-hover: rgba(255, 255, 255, 0.08);
            --text-primary: #ffffff;
            --text-secondary: #a0aec0;
            --text-muted: #4a5568;
            --accent: #f7931a;
            --accent-hover: #e8820a;
            --success: #48bb78;
            --error: #e53e3e;
            --warning: #ed8936;
            --border: rgba(255, 255, 255, 0.1);
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen, Ubuntu, sans-serif;
            background: var(--bg-primary);
            color: var(--text-primary);
            min-height: 100vh;
            min-height: 100dvh;
            overflow-x: hidden;
        }

        /* Lock Screen */
        .lock-screen {
            position: fixed;
            inset: 0;
            background: var(--bg-primary);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            z-index: 1000;
            padding: 2rem;
        }

        .lock-screen.hidden {
            display: none;
        }

        .lock-logo {
            font-size: 4rem;
            margin-bottom: 2rem;
        }

        .lock-title {
            font-size: 1.5rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
        }

        .lock-subtitle {
            color: var(--text-secondary);
            margin-bottom: 2rem;
        }

        .pin-dots {
            display: flex;
            gap: 1rem;
            margin-bottom: 2rem;
        }

        .pin-dot {
            width: 16px;
            height: 16px;
            border-radius: 50%;
            background: var(--border);
            transition: background 0.2s;
        }

        .pin-dot.filled {
            background: var(--accent);
        }

        .pin-dot.error {
            background: var(--error);
            animation: shake 0.5s;
        }

        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            25% { transform: translateX(-5px); }
            75% { transform: translateX(5px); }
        }

        .pin-pad {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1rem;
            max-width: 280px;
        }

        .pin-key {
            width: 70px;
            height: 70px;
            border-radius: 50%;
            background: var(--bg-card);
            border: 1px solid var(--border);
            color: var(--text-primary);
            font-size: 1.5rem;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .pin-key:hover {
            background: var(--bg-card-hover);
        }

        .pin-key:active {
            transform: scale(0.95);
        }

        .pin-key.empty {
            background: transparent;
            border: none;
            cursor: default;
        }

        .pin-key.backspace {
            font-size: 1.2rem;
        }

        .password-fallback {
            margin-top: 2rem;
        }

        .password-fallback input {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 0.75rem 1rem;
            color: var(--text-primary);
            font-size: 1rem;
            width: 100%;
            margin-bottom: 1rem;
        }

        .password-fallback input:focus {
            outline: none;
            border-color: var(--accent);
        }

        /* App Shell */
        .app {
            display: none;
            flex-direction: column;
            min-height: 100vh;
            min-height: 100dvh;
        }

        .app.visible {
            display: flex;
        }

        /* Header */
        .header {
            position: sticky;
            top: 0;
            background: rgba(15, 15, 35, 0.9);
            backdrop-filter: blur(20px);
            border-bottom: 1px solid var(--border);
            padding: 0.75rem 1rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            z-index: 100;
            flex-wrap: wrap;
        }

        .header-left {
            display: flex;
            align-items: center;
            gap: 1rem;
            flex: 1;
            min-width: 0;
        }

        .header-title {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-weight: 600;
            flex-shrink: 0;
        }

        .header-store-selector {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            flex: 1;
            min-width: 0;
            max-width: 350px;
        }

        .store-selector-label {
            font-size: 0.75rem;
            color: var(--text-secondary);
            white-space: nowrap;
            flex-shrink: 0;
        }

        .header-store-selector select {
            flex: 1;
            min-width: 0;
            padding: 0.5rem 2rem 0.5rem 0.75rem;
            background-color: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 8px;
            color: var(--text-primary);
            font-size: 0.875rem;
            font-weight: 500;
            cursor: pointer;
            appearance: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%239ca3af' stroke-width='2'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 0.5rem center;
            text-overflow: ellipsis;
        }

        /* Style the open dropdown list to match the dark theme. <option>
           elements inherit OS/browser defaults regardless of the <select>'s
           own styling, so without this the open list shows light-on-light
           and is unreadable. */
        .header-store-selector select option {
            background-color: var(--bg-secondary);
            color: var(--text-primary);
        }

        .header-store-selector select:focus {
            outline: none;
            border-color: var(--accent);
        }

        .header-actions {
            display: flex;
            gap: 0.5rem;
            flex-shrink: 0;
        }

        /* Mobile responsive header */
        @media (max-width: 500px) {
            .header {
                padding: 0.5rem;
            }

            .header-left {
                flex-direction: column;
                align-items: stretch;
                gap: 0.5rem;
            }

            .header-store-selector {
                max-width: none;
                width: 100%;
                order: 2;
            }

            .header-title {
                order: 1;
            }

            .store-selector-label {
                display: none;
            }
        }

        .icon-btn {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: var(--bg-card);
            border: 1px solid var(--border);
            color: var(--text-primary);
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.2s;
        }

        .icon-btn:hover {
            background: var(--bg-card-hover);
        }

        /* Navigation */
        .nav {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            background: rgba(15, 15, 35, 0.95);
            backdrop-filter: blur(20px);
            border-top: 1px solid var(--border);
            display: flex;
            justify-content: space-around;
            padding: 0.5rem 0;
            padding-bottom: max(0.5rem, env(safe-area-inset-bottom));
            z-index: 100;
        }

        .nav-item {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 0.25rem;
            padding: 0.5rem 1rem;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 0.75rem;
            transition: color 0.2s;
            cursor: pointer;
            background: none;
            border: none;
        }

        .nav-item.active {
            color: var(--accent);
        }

        .nav-item svg {
            width: 24px;
            height: 24px;
        }

        /* Main Content */
        .main {
            flex: 1;
            padding: 1rem;
            padding-bottom: calc(5rem + env(safe-area-inset-bottom));
            max-width: 800px;
            margin: 0 auto;
            width: 100%;
        }

        /* Views */
        .view {
            display: none;
        }

        .view.active {
            display: block;
        }

        /* Balance Card */
        .balance-card {
            background: linear-gradient(135deg, var(--accent) 0%, #d97706 100%);
            border-radius: 20px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            color: white;
        }

        .balance-label {
            font-size: 0.875rem;
            opacity: 0.9;
            margin-bottom: 0.5rem;
        }

        .balance-amount {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 0.25rem;
        }

        .balance-unit {
            font-size: 0.875rem;
            opacity: 0.8;
        }

        .balance-actions {
            display: flex;
            gap: 0.75rem;
            margin-top: 1rem;
        }

        .balance-btn {
            flex: 1;
            padding: 0.75rem;
            background: rgba(255, 255, 255, 0.2);
            border: none;
            border-radius: 12px;
            color: white;
            font-size: 0.875rem;
            font-weight: 500;
            cursor: pointer;
            transition: background 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
        }

        .balance-btn:hover {
            background: rgba(255, 255, 255, 0.3);
        }

        /* Cards */
        .card {
            background: var(--bg-card);
            border-radius: 16px;
            border: 1px solid var(--border);
            margin-bottom: 1rem;
            overflow: hidden;
        }

        .card-header {
            padding: 1rem;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .card-title {
            font-weight: 600;
        }

        .card-body {
            padding: 1rem;
        }

        /* Lists */
        .list-item {
            display: flex;
            align-items: center;
            gap: 1rem;
            padding: 1rem;
            border-bottom: 1px solid var(--border);
            cursor: pointer;
            transition: background 0.2s;
        }

        .list-item:last-child {
            border-bottom: none;
        }

        .list-item:hover {
            background: var(--bg-card-hover);
        }

        .list-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
        }

        .list-icon.success { background: rgba(72, 187, 120, 0.2); }
        .list-icon.pending { background: rgba(247, 147, 26, 0.2); }
        .list-icon.expired { background: rgba(229, 62, 62, 0.2); }

        .list-content {
            flex: 1;
            min-width: 0;
        }

        .list-title {
            font-weight: 500;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .list-subtitle {
            font-size: 0.875rem;
            color: var(--text-secondary);
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .list-amount {
            text-align: right;
        }

        .list-amount-value {
            font-weight: 600;
        }

        .list-amount-status {
            font-size: 0.75rem;
            padding: 0.25rem 0.5rem;
            border-radius: 4px;
            display: inline-block;
        }

        .list-amount-status.settled { background: rgba(72, 187, 120, 0.2); color: var(--success); }
        .list-amount-status.new, .list-amount-status.processing { background: rgba(247, 147, 26, 0.2); color: var(--accent); }
        .list-amount-status.expired { background: rgba(229, 62, 62, 0.2); color: var(--error); }

        /* Forms */
        .form-group {
            margin-bottom: 1rem;
        }

        .form-label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 500;
        }

        .form-input {
            width: 100%;
            padding: 0.75rem 1rem;
            background: rgba(0, 0, 0, 0.2);
            border: 1px solid var(--border);
            border-radius: 12px;
            color: var(--text-primary);
            font-size: 1rem;
            transition: border-color 0.2s;
        }

        .form-input:focus {
            outline: none;
            border-color: var(--accent);
        }

        .form-help {
            font-size: 0.875rem;
            color: var(--text-secondary);
            margin-top: 0.5rem;
        }

        /* Buttons */
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            padding: 0.75rem 1.5rem;
            background: var(--accent);
            color: white;
            border: none;
            border-radius: 12px;
            font-size: 1rem;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.2s;
        }

        .btn:hover {
            background: var(--accent-hover);
        }

        .btn:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        .btn-secondary {
            background: var(--bg-card);
            border: 1px solid var(--border);
        }

        .btn-secondary:hover {
            background: var(--bg-card-hover);
        }

        .btn-danger {
            background: var(--error);
        }

        .btn-full {
            width: 100%;
        }

        .btn-icon {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            background: rgba(255,255,255,0.1);
            border: 1px solid rgba(255,255,255,0.1);
            color: var(--text-primary);
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 14px;
            transition: background 0.2s;
        }

        .btn-icon:hover {
            background: rgba(255,255,255,0.15);
        }

        /* Toggle */
        .toggle-container {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.5rem 0;
        }

        .toggle {
            position: relative;
            width: 50px;
            height: 28px;
        }

        .toggle input {
            opacity: 0;
            width: 0;
            height: 0;
        }

        .toggle-slider {
            position: absolute;
            cursor: pointer;
            inset: 0;
            background: var(--text-muted);
            border-radius: 28px;
            transition: background 0.3s;
        }

        .toggle-slider::before {
            position: absolute;
            content: "";
            width: 22px;
            height: 22px;
            left: 3px;
            bottom: 3px;
            background: white;
            border-radius: 50%;
            transition: transform 0.3s;
        }

        .toggle input:checked + .toggle-slider {
            background: var(--accent);
        }

        .toggle input:checked + .toggle-slider::before {
            transform: translateX(22px);
        }

        /* Modal */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.7);
            display: flex;
            align-items: flex-end;
            justify-content: center;
            z-index: 200;
            opacity: 0;
            visibility: hidden;
            transition: all 0.3s;
        }

        .modal-overlay.visible {
            opacity: 1;
            visibility: visible;
        }

        .modal {
            background: var(--bg-secondary);
            border-radius: 24px 24px 0 0;
            padding: 1.5rem;
            width: 100%;
            max-width: 500px;
            max-height: 90vh;
            overflow-y: auto;
            transform: translateY(100%);
            transition: transform 0.3s;
        }

        .modal-overlay.visible .modal {
            transform: translateY(0);
        }

        .modal-handle {
            width: 40px;
            height: 4px;
            background: var(--text-muted);
            border-radius: 2px;
            margin: 0 auto 1.5rem;
        }

        .modal-title {
            font-size: 1.25rem;
            font-weight: 600;
            margin-bottom: 1rem;
        }

        /* Token Display */
        .token-display {
            background: rgba(0, 0, 0, 0.3);
            border-radius: 12px;
            padding: 1rem;
            font-family: monospace;
            font-size: 0.75rem;
            word-break: break-all;
            margin: 1rem 0;
            max-height: 150px;
            overflow-y: auto;
        }

        /* QR Container in Modal */
        .modal-qr {
            background: white;
            border-radius: 16px;
            padding: 1.5rem;
            display: flex;
            justify-content: center;
            align-items: center;
            margin: 1.5rem 0;
            width: 100%;
            box-sizing: border-box;
        }

        /* Store Info Items */
        .store-info-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.75rem 0;
            border-bottom: 1px solid var(--border);
        }

        .store-info-item:last-child {
            border-bottom: none;
        }

        .store-info-label {
            font-size: 0.875rem;
            color: var(--text-secondary);
        }

        .store-info-value {
            font-size: 0.875rem;
            font-weight: 500;
            color: var(--text-primary);
            word-break: break-all;
            text-align: right;
            max-width: 60%;
        }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 3rem 1rem;
            color: var(--text-secondary);
        }

        .empty-state-icon {
            font-size: 3rem;
            margin-bottom: 1rem;
            opacity: 0.5;
        }

        /* Toast */
        .toast {
            position: fixed;
            bottom: calc(5rem + env(safe-area-inset-bottom) + 1rem);
            left: 50%;
            transform: translateX(-50%) translateY(100px);
            background: var(--bg-secondary);
            border: 1px solid var(--border);
            padding: 0.75rem 1.5rem;
            border-radius: 12px;
            font-size: 0.875rem;
            z-index: 300;
            transition: transform 0.3s;
        }

        .toast.show {
            transform: translateX(-50%) translateY(0);
        }

        .toast.success {
            border-color: var(--success);
        }

        .toast.error {
            border-color: var(--error);
        }

        .toast.info {
            border-color: #3b82f6;
        }

        /* Loading */
        .loading {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem;
        }

        .spinner {
            width: 30px;
            height: 30px;
            border: 3px solid var(--border);
            border-top-color: var(--accent);
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            to { transform: rotate(360deg); }
        }

        @media (min-width: 768px) {
            .nav {
                position: fixed;
                left: 0;
                top: 0;
                bottom: 0;
                right: auto;
                width: 80px;
                flex-direction: column;
                justify-content: flex-start;
                padding: 1rem 0;
                border-top: none;
                border-right: 1px solid var(--border);
            }

            .main {
                margin-left: 80px;
                padding-bottom: 2rem;
            }

            .header {
                margin-left: 80px;
            }

            .modal {
                border-radius: 24px;
                margin: auto;
            }
        }
    </style>
</head>
<body>
    <!-- Lock Screen -->
    <div class="lock-screen" id="lock-screen">
        <div class="lock-logo">&#9889;</div>
        <div class="lock-title">CashuPayServer</div>
        <div class="lock-subtitle">Enter PIN to unlock</div>
        <div class="lock-note" id="lock-note" style="display: none; max-width: 22rem; margin: 0 auto 1rem; font-size: 0.8rem; color: #a0aec0; line-height: 1.5;">
            The PIN hides this screen on your device. It does not end your server session —
            use <strong>Log out</strong> for that.
        </div>

        <div class="pin-dots" id="pin-dots">
            <div class="pin-dot"></div>
            <div class="pin-dot"></div>
            <div class="pin-dot"></div>
            <div class="pin-dot"></div>
        </div>

        <div class="pin-pad" id="pin-pad">
            <button class="pin-key" data-key="1">1</button>
            <button class="pin-key" data-key="2">2</button>
            <button class="pin-key" data-key="3">3</button>
            <button class="pin-key" data-key="4">4</button>
            <button class="pin-key" data-key="5">5</button>
            <button class="pin-key" data-key="6">6</button>
            <button class="pin-key" data-key="7">7</button>
            <button class="pin-key" data-key="8">8</button>
            <button class="pin-key" data-key="9">9</button>
            <button class="pin-key empty"></button>
            <button class="pin-key" data-key="0">0</button>
            <button class="pin-key backspace" data-key="back">&#8592;</button>
        </div>

        <div class="password-fallback" id="password-fallback">
            <input type="password" id="password-input" placeholder="Enter password">
            <button class="btn btn-full" id="password-submit">Unlock</button>
        </div>
    </div>

    <!-- App -->
    <div class="app" id="app">
        <header class="header">
            <div class="header-left">
                <div class="header-title">
                    <span>&#9889;</span>
                    <span id="header-text">Dashboard</span>
                </div>
                <div class="header-store-selector" id="header-store-selector">
                    <span class="store-selector-label">Selected Store:</span>
                    <select id="store-select">
                        <option value="">Loading stores...</option>
                    </select>
                </div>
            </div>
            <div class="header-actions">
                <button class="icon-btn" id="refresh-btn" title="Refresh">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M23 4v6h-6M1 20v-6h6"></path>
                        <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
                    </svg>
                </button>
                <button class="icon-btn" id="lock-btn" title="Lock">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                        <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                    </svg>
                </button>
            </div>
        </header>

        <main class="main">
            <!-- Dashboard View -->
            <div class="view active" id="view-dashboard">
                <div class="balance-card">
                    <div class="balance-label">Total Balance</div>
                    <div class="balance-amount" id="balance-amount">---</div>
                    <div class="balance-unit" id="balance-unit">sats</div>
                    <div class="balance-unit" id="balance-fiat" style="display: none; margin-top: 0.15rem;"></div>
                    <div class="balance-actions">
                        <button class="balance-btn" id="btn-withdraw">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M12 5v14M5 12l7-7 7 7"></path>
                            </svg>
                            Withdraw
                        </button>
                        <button class="balance-btn" id="btn-export">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12"></path>
                            </svg>
                            Export Token
                        </button>
                        <button class="balance-btn" id="btn-request">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"></path>
                            </svg>
                            Request
                        </button>
                    </div>
                </div>

                <div class="card" id="exposure-banner" role="alert" style="display: none; border: 2px solid #e53e3e;">
                    <div class="card-header">
                        <div class="card-title" style="color: #e53e3e;">Your money is at risk</div>
                    </div>
                    <div id="exposure-banner-body"></div>
                    <div style="margin-top: 0.75rem;">
                        <button class="btn" type="button" id="exposure-move-btn">Move the data out of the website for me</button>
                        <div id="exposure-move-result" style="margin-top: 0.5rem;"></div>
                    </div>
                </div>

                <div class="card" id="diagnostics-card" style="display: none;">
                    <div class="card-header">
                        <div class="card-title" id="diagnostics-title">Needs attention</div>
                        <button class="btn btn-secondary btn-sm" id="run-background-btn" type="button">Run once now</button>
                    </div>
                    <div class="card-body" id="diagnostics-body"></div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div class="card-title">Recent Invoices</div>
                    </div>
                    <div id="recent-invoices">
                        <div class="loading"><div class="spinner"></div></div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div class="card-title">Recent Transfers</div>
                    </div>
                    <div id="recent-transfers">
                        <div class="loading"><div class="spinner"></div></div>
                    </div>
                </div>
            </div>

            <!-- Invoices View -->
            <div class="view" id="view-invoices">
                <div class="card">
                    <div class="card-header">
                        <div class="card-title">All Invoices</div>
                        <button class="btn" id="btn-new-invoice">+ New Invoice</button>
                    </div>
                    <div id="all-invoices">
                        <div class="loading"><div class="spinner"></div></div>
                    </div>
                </div>
            </div>

            <!-- Store Settings View -->
            <div class="view" id="view-stores">
                <div id="store-settings-content">
                    <div class="card">
                        <div class="card-header">
                            <div class="card-title">Store Info</div>
                            <button class="btn btn-secondary" id="btn-edit-store">Edit</button>
                        </div>
                        <div class="card-body">
                            <div class="store-info-item">
                                <span class="store-info-label">Store Name</span>
                                <span class="store-info-value" id="store-settings-name">-</span>
                            </div>
                            <div class="store-info-item">
                                <span class="store-info-label">Store ID</span>
                                <span class="store-info-value" id="store-settings-id">-</span>
                            </div>
                            <div class="store-info-item">
                                <span class="store-info-label">Mint URL</span>
                                <span class="store-info-value" id="store-settings-mint">-</span>
                            </div>
                            <div class="store-info-item">
                                <span class="store-info-label">Unit</span>
                                <span class="store-info-value" id="store-settings-unit">-</span>
                            </div>
                            <button class="btn btn-secondary" id="btn-change-mint" style="margin-top: 0.75rem; padding: 0.3rem 0.7rem; font-size: 0.8rem;">Change mint / unit</button>

                            <div id="mint-change-editor" style="display: none; margin-top: 0.75rem; padding: 0.75rem; border: 1px solid rgba(247,147,26,0.35); border-radius: 8px;">
                                <p class="form-help" style="margin: 0 0 0.5rem;">
                                    ⚠️ Changing the mint or unit leaves this store's current balance behind at the
                                    old mint. Withdraw or export it first — it stays recoverable below, but only
                                    while the old mint is online.
                                </p>
                                <div class="form-group">
                                    <label class="form-label">New Mint URL</label>
                                    <input type="text" class="form-input" id="edit-mint-url" placeholder="https://mint.example">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">Unit</label>
                                    <input type="text" class="form-input" id="edit-mint-unit" value="sat" placeholder="sat">
                                </div>
                                <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
                                    <button class="btn" id="btn-save-mint-change">Save</button>
                                    <button class="btn btn-secondary" id="btn-cancel-mint-change">Cancel</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <div class="card-title">API Keys</div>
                            <button class="btn" id="btn-create-api-key">+ New</button>
                        </div>
                        <div id="store-api-keys">
                            <div class="loading"><div class="spinner"></div></div>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <div class="card-title">Auto-Withdraw to Lightning Address</div>
                        </div>
                        <div class="card-body">
                            <div class="form-group">
                                <label class="form-label">Lightning Address</label>
                                <input type="text" class="form-input" id="auto-melt-address"
                                       placeholder="user@wallet.com">
                                <p class="form-help">e.g., yourname@walletofsatoshi.com, yourname@blink.sv</p>
                            </div>

                            <div class="toggle-container">
                                <span>Auto-withdraw when balance reaches threshold</span>
                                <label class="toggle">
                                    <input type="checkbox" id="auto-melt-enabled">
                                    <span class="toggle-slider"></span>
                                </label>
                            </div>

                            <div class="form-group" style="margin-top: 1rem;">
                                <label class="form-label" id="auto-melt-threshold-label">Threshold (<span class="unit-label">SAT</span>)</label>
                                <input type="number" class="form-input" id="auto-melt-threshold"
                                       value="2000" min="1" step="1">
                            </div>

                            <div style="padding: 0.75rem; background: rgba(247, 147, 26, 0.1); border-radius: 8px; margin-top: 1rem; font-size: 0.85rem; color: var(--text-secondary);">
                                Auto-withdrawals include a <?php echo CASHUPAY_DONATION_PERCENT; ?>% donation to support CashuPayServer development. Use manual withdrawal to opt out.
                            </div>

                            <button class="btn btn-full" id="btn-save-auto-melt" style="margin-top: 1rem;">
                                Save Settings
                            </button>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <div class="card-title">Exchange Rate Settings</div>
                        </div>
                        <div class="card-body">
                            <div class="form-group">
                                <label class="form-label">Primary Rate Provider</label>
                                <select class="form-input" id="price-provider-primary">
                                    <option value="coingecko">CoinGecko</option>
                                    <option value="binance">Binance</option>
                                    <option value="kraken">Kraken</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Backup Rate Provider</label>
                                <select class="form-input" id="price-provider-secondary">
                                    <option value="binance">Binance</option>
                                    <option value="coingecko">CoinGecko</option>
                                    <option value="kraken">Kraken</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Exchange Fee (%)</label>
                                <input type="number" class="form-input" id="exchange-fee-percent"
                                       value="0" min="0" max="10" step="0.1">
                                <p class="form-help">Fee added to currency conversions (0-10%)</p>
                            </div>
                            <div class="form-group" id="display-currency-group">
                                <label class="form-label" for="display-currency">Also show the balance in</label>
                                <select class="form-input" id="display-currency">
                                    <option value="">Nothing (sats only)</option>
                                    <?php foreach (ExchangeRates::DASHBOARD_FIAT_CURRENCIES as $cpsFiat): ?>
                                    <option value="<?php echo $cpsFiat; ?>"><?php echo $cpsFiat; ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="form-help">An approximate value under your balance, and the currency the
                                    Request button starts with. Only this dashboard uses it: prices in your shop and
                                    what customers pay do not change.</p>
                            </div>
                            <button class="btn btn-full" id="btn-save-exchange-settings">Save Settings</button>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <div class="card-title">Recover Funds From a Previous Mint</div>
                            <button class="btn btn-secondary" id="btn-scan-stranded">Scan</button>
                        </div>
                        <div class="card-body">
                            <p class="form-help" style="margin-top: 0;">
                                Changing a store's mint or unit leaves any existing balance behind in the
                                old mint's wallet, where the normal balance and withdraw screens can't see it.
                                This finds that stranded ecash and exports it as a claimable Cashu token.
                            </p>
                            <div id="stranded-results" style="margin-top: 0.75rem;"></div>
                            <details style="margin-top: 1rem;">
                                <summary style="cursor: pointer; color: var(--text-secondary); font-size: 0.85rem;">
                                    Recover from a mint I know (manual)
                                </summary>
                                <div style="margin-top: 0.75rem; display: flex; flex-direction: column; gap: 0.5rem;">
                                    <input type="text" class="form-input" id="stranded-manual-mint" placeholder="https://old-mint.example">
                                    <input type="text" class="form-input" id="stranded-manual-unit" placeholder="unit (sat, usd, …)" value="sat">
                                    <button class="btn btn-secondary" id="btn-stranded-manual">Export from this mint</button>
                                </div>
                            </details>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <div class="card-title">Danger Zone</div>
                        </div>
                        <div class="card-body">
                            <button class="btn btn-danger btn-full" id="btn-delete-store">
                                Delete Store
                            </button>
                        </div>
                    </div>
                </div>

                <div id="store-settings-empty" style="display: none;">
                    <div class="empty-state">
                        <div class="empty-state-icon">🏪</div>
                        <p>No store selected</p>
                        <button class="btn" id="btn-create-store" style="margin-top: 1rem;">Create Store</button>
                    </div>
                </div>
            </div>

            <!-- Settings View (Global) -->
            <div class="view" id="view-settings">
                <div class="card">
                    <div class="card-header">
                        <div class="card-title">Wallet backup</div>
                    </div>
                    <div class="card-body">
                        <p class="form-help" style="margin-bottom: 0.75rem;">
                            The seed phrase restores the wallet's funds. It does <em>not</em> restore
                            invoices, API keys, webhooks, transfers or settings &mdash; download the
                            database for that.
                        </p>
                        <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
                            <button class="btn btn-secondary" type="button" id="reveal-seed-btn">Show seed phrase</button>
                            <button class="btn btn-secondary" type="button" id="recovery-sheet-btn">Print recovery sheet</button>
                            <button class="btn btn-secondary" type="button" id="recovery-file-btn">Download recovery sheet (text)</button>
                            <button class="btn btn-secondary" type="button" id="download-backup-btn">Download database backup</button>
                        </div>
                        <p class="form-help" style="margin-top: 0.5rem;">
                            The recovery sheet has the seed phrase <em>and</em> every payment service this store
                            has used. If this website is ever lost, both are needed to get all the money back.
                            Keep it like cash: printed or on a USB stick, never in email or a cloud folder.
                        </p>
                        <p class="form-help" style="margin-top: 0.75rem;">
                            Data folder on the server (keep it when you upgrade, copy it for a full backup):
                            <code style="word-break: break-all;" id="data-folder-path">&hellip;</code>
                        </p>
                        <div id="data-folder-move" style="display: none; margin-top: 0.75rem; padding: 0.75rem; border: 1px solid var(--border); border-radius: 8px;">
                            <p class="form-help" id="data-folder-move-text" style="margin-bottom: 0.5rem;"></p>
                            <button class="btn btn-secondary" type="button" id="data-folder-move-btn" style="display: none;">Move it out of the website</button>
                            <div id="data-folder-move-result" style="margin-top: 0.5rem;"></div>
                        </div>
                        <p class="form-help" style="margin-top: 0.75rem;">
                            <strong>To restore</strong> the database backup, for example on a new server: install
                            CashuPayServer there and open its setup. At the
                            <?php echo Urls::isWordPress() ? '&ldquo;Create Store&rdquo;' : 'password'; ?> step, open
                            &ldquo;Moving from another server? Start from a backup file&rdquo; and upload the downloaded
                            <code>.sqlite</code> file. Only do this on a new, empty setup.
                            <?php if (!Urls::isWordPress()): ?>
                                You then log in there with this installation's admin password, the one in use when the backup was made.
                            <?php endif; ?>
                            The new server checks every wallet's balance with its payment service before it takes payments again.
                        </p>
                        <div id="seed-reveal-box" style="display: none; margin-top: 1rem; padding: 1rem; background: rgba(0,0,0,0.3); border: 1px solid var(--border); border-radius: 8px;">
                            <p style="color: var(--danger); font-size: 0.85rem; margin-bottom: 0.5rem;">
                                Anyone with these words can spend this store's funds. Write them down
                                offline and never enter them into another wallet while this store is in use.
                            </p>
                            <code id="seed-reveal-text" style="display: block; word-break: break-word; user-select: all; line-height: 1.7;"></code>
                            <button class="btn btn-secondary" type="button" id="hide-seed-btn" style="margin-top: 0.75rem;">Hide</button>
                        </div>
                    </div>
                </div>

                <div class="card" id="proxy-card">
                    <div class="card-header">
                        <div class="card-title">Visitor addresses</div>
                    </div>
                    <div class="card-body">
                        <p class="form-help" style="margin-bottom: 0.75rem;">
                            Login and request limits count attempts per visitor address. If your site runs
                            behind a cache, a load balancer or Cloudflare, this server has to read the real
                            address from what that service passes along. <strong>Automatic</strong> handles
                            that on almost every hosting setup &mdash; change it only if the address below is wrong.
                        </p>
                        <div id="proxy-seen" class="form-help" style="margin-bottom: 0.75rem;"></div>
                        <label style="display: flex; gap: 0.5rem; align-items: flex-start; margin-bottom: 0.4rem;">
                            <input type="radio" name="proxy-mode" value="auto" style="margin-top: 0.2rem;">
                            <span><strong>Automatic</strong> (recommended)</span>
                        </label>
                        <label style="display: flex; gap: 0.5rem; align-items: flex-start; margin-bottom: 0.4rem;">
                            <input type="radio" name="proxy-mode" value="direct" style="margin-top: 0.2rem;">
                            <span><strong>Visitors connect directly</strong> &mdash; no cache, proxy or Cloudflare in front of this site</span>
                        </label>
                        <label style="display: flex; gap: 0.5rem; align-items: flex-start; margin-bottom: 0.4rem;">
                            <input type="radio" name="proxy-mode" value="custom" style="margin-top: 0.2rem;">
                            <span><strong>Only these proxies</strong> (for advanced setups; your hosting provider can tell you the addresses)</span>
                        </label>
                        <div id="proxy-custom" style="display: none; margin: 0.5rem 0 0 1.5rem;">
                            <textarea class="form-input" id="proxy-list" rows="3"
                                      placeholder="One address or range per line, e.g. 203.0.113.5 or 10.0.0.0/8"></textarea>
                            <label style="display: flex; gap: 0.5rem; align-items: center; margin-top: 0.4rem;">
                                <input type="checkbox" id="proxy-cloudflare"> <span>Also trust Cloudflare</span>
                            </label>
                        </div>
                        <button class="btn btn-secondary btn-full" type="button" id="btn-save-proxy" style="margin-top: 0.75rem;">Save</button>
                    </div>
                </div>

                <?php if (!Urls::isWordPress()): ?>
                <div class="card">
                    <div class="card-header">
                        <div class="card-title">Server URL Mode</div>
                    </div>
                    <div class="card-body">
                        <div class="form-group">
                            <label class="form-label">Current Server URL</label>
                            <code id="current-server-url" style="display: block; background: rgba(0,0,0,0.2); padding: 0.75rem; border-radius: 8px; font-size: 0.9rem; word-break: break-all; user-select: all;">
                                <?php echo htmlspecialchars(Urls::server()); ?>
                            </code>
                            <p class="form-help">This URL is used for e-commerce plugin integration</p>
                        </div>

                        <div class="form-group">
                            <label class="form-label">URL Mode</label>
                            <div id="url-mode-options" style="display: flex; flex-direction: column; gap: 0.5rem;">
                                <label style="display: flex; align-items: center; gap: 0.75rem; padding: 0.75rem; background: rgba(0,0,0,0.2); border-radius: 8px; cursor: pointer;">
                                    <input type="radio" name="url_mode" value="direct" id="url-mode-direct" style="width: 18px; height: 18px;">
                                    <span>
                                        <span style="display: block; font-weight: 500;">Direct URLs</span>
                                        <span style="display: block; font-size: 0.85rem; color: var(--text-secondary);">/api/v1/... (requires server rewrite rules)</span>
                                    </span>
                                    <span id="url-mode-direct-status" style="margin-left: auto; font-size: 0.75rem;"></span>
                                </label>
                                <label style="display: flex; align-items: center; gap: 0.75rem; padding: 0.75rem; background: rgba(0,0,0,0.2); border-radius: 8px; cursor: pointer;">
                                    <input type="radio" name="url_mode" value="router" id="url-mode-router" style="width: 18px; height: 18px;">
                                    <span>
                                        <span style="display: block; font-weight: 500;">Router.php URLs</span>
                                        <span style="display: block; font-size: 0.85rem; color: var(--text-secondary);">/router.php/api/v1/... (works on any PHP host)</span>
                                    </span>
                                    <span id="url-mode-router-status" style="margin-left: auto; font-size: 0.75rem;"></span>
                                </label>
                            </div>
                        </div>

                        <div style="display: flex; gap: 0.5rem;">
                            <button class="btn btn-secondary" id="btn-detect-url-mode" style="flex: 1;">
                                Re-detect
                            </button>
                            <button class="btn" id="btn-save-url-mode" style="flex: 1;">
                                Save
                            </button>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="card">
                    <div class="card-header">
                        <div class="card-title">Security</div>
                    </div>
                    <div class="card-body">
                        <button class="btn btn-secondary btn-full" id="btn-set-pin">
                            Set/Change screen PIN
                        </button>
                        <?php if (!$isWp): ?>
                        <button class="btn btn-secondary btn-full" id="btn-change-password" style="margin-top: 0.5rem;">
                            Change password
                        </button>
                        <button class="btn btn-secondary btn-full" id="btn-logout-everywhere" style="margin-top: 0.5rem;">
                            Log out on all devices
                        </button>
                        <?php endif; ?>
                        <button class="btn btn-danger btn-full" id="btn-logout" style="margin-top: 0.5rem;">
                            Logout
                        </button>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div class="card-title">Alerts</div>
                    </div>
                    <div class="card-body">
                        <p class="form-help" style="margin-bottom: 0.75rem;">
                            Get a message when something needs you: customers cannot pay, automatic
                            withdrawals keep failing, or a security update is out. At most one message a day
                            per problem. Leave both empty to see problems only here on the dashboard.
                        </p>
                        <div class="form-group">
                            <label class="form-label" for="alert-email">Email address</label>
                            <input type="email" class="form-input" id="alert-email" placeholder="you@example.com">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="alert-npub">Nostr public key (npub), for a private message</label>
                            <input type="text" class="form-input" id="alert-npub" placeholder="npub1…" autocomplete="off" spellcheck="false">
                            <p class="form-help" style="margin-top: 0.4rem;">
                                Messages come from this server's own key, <code style="word-break: break-all;"
                                id="alert-sender-npub">&hellip;</code>.
                            </p>
                        </div>
                        <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
                            <button class="btn btn-secondary" type="button" onclick="saveAlerts(false)">Save</button>
                            <button class="btn btn-secondary" type="button" onclick="saveAlerts(true)">Save and send a test alert</button>
                        </div>
                    </div>
                </div>
                <script>
                async function saveAlerts(test) {
                    try {
                        const response = await postWithCsrf(window.location.pathname, new URLSearchParams({
                            action: 'save_alerts',
                            email: document.getElementById('alert-email').value.trim(),
                            npub: document.getElementById('alert-npub').value.trim(),
                            test: test ? '1' : '',
                        }));
                        const result = await response.json().catch(() => ({}));
                        showToast(response.ok ? (result.message || 'Saved') : (result.error || 'Could not save'),
                            response.ok ? 'success' : 'error');
                    } catch (e) {
                        showToast('Could not save', 'error');
                    }
                }
                </script>

                <div class="card" id="background-card">
                    <div class="card-header">
                        <div class="card-title">Background checks</div>
                    </div>
                    <div class="card-body">
                        <p class="form-help" style="margin-bottom: 0.75rem;">
                            Background checks mark paid orders as paid, tell your shop, send your automatic payouts
                            and finish interrupted work. <span id="background-last-run"></span>
                        </p>
                        <?php if ($isWp): ?>
                        <p class="form-help" style="margin-bottom: 0.75rem;">
                            In WordPress they run by themselves when your site has visitors (WordPress's scheduled
                            tasks). If your host has switched those off, or your site goes hours without visitors,
                            send this message to your hosting provider's support:
                        </p>
                        <textarea class="form-input" id="background-host-message" readonly rows="6" style="width: 100%; font-size: 0.85rem;"></textarea>
                        <button class="btn btn-secondary" type="button" style="margin-top: 0.5rem;" onclick="copyBackgroundText('background-host-message')">Copy message</button>
                        <?php else: ?>
                        <p class="form-help" style="margin-bottom: 0.75rem;">
                            They run by themselves whenever your shop or this dashboard is visited. If your shop
                            sometimes goes hours without visitors, have a free web-cron service open this address
                            every 5 minutes:
                        </p>
                        <code id="background-cron-url" style="display: block; background: rgba(0,0,0,0.2); padding: 0.75rem; border-radius: 8px; font-size: 0.85rem; word-break: break-all; user-select: all;">&hellip;</code>
                        <button class="btn btn-secondary" type="button" style="margin-top: 0.5rem;" onclick="copyBackgroundText('background-cron-url')">Copy address</button>
                        <ol class="form-help" style="margin: 0.75rem 0 0 1.1rem; line-height: 1.6;">
                            <li>Open a web-cron service such as cron-job.org and create a free account.</li>
                            <li>Create a new job (&ldquo;Create cronjob&rdquo;) and paste the address above as its URL.</li>
                            <li>Choose &ldquo;every 5 minutes&rdquo; and save. The time under &ldquo;Last run&rdquo; here then stays recent.</li>
                        </ol>
                        <details style="margin-top: 0.75rem;">
                            <summary class="form-help" style="cursor: pointer;">Or use your hosting control panel's Cron Jobs</summary>
                            <p class="form-help" style="margin: 0.5rem 0;">
                                In cPanel: Advanced &rarr; Cron Jobs, choose <strong>Once Per Minute</strong> and paste this as the command:
                            </p>
                            <code id="background-cron-command" style="display: block; background: rgba(0,0,0,0.2); padding: 0.75rem; border-radius: 8px; font-size: 0.8rem; word-break: break-all; user-select: all;">&hellip;</code>
                        </details>
                        <p class="form-help" style="margin-top: 0.5rem;">
                            The key in this address works like a password: give it only to the service that opens it.
                        </p>
                        <?php endif; ?>
                        <p class="form-help" style="margin-top: 0.75rem;">
                            The uptime monitoring address below only watches; it does not run these checks.
                        </p>
                        <button class="btn btn-secondary" type="button" id="btn-background-run-once" style="margin-top: 0.5rem;" onclick="runBackgroundOnce(this)">Run once now</button>
                    </div>
                </div>
                <script>
                async function loadBackgroundChecks() {
                    try {
                        const response = await fetch(`${adminUrl}?api=background_checks`);
                        if (!response.ok) return;
                        const data = await response.json();
                        const last = document.getElementById('background-last-run');
                        last.textContent = data.secondsAgo === null
                            ? 'Last run: never.'
                            : `Last run: ${data.secondsAgo < 120 ? 'just now' : Math.round(data.secondsAgo / 60) + ' minutes ago'}.`;
                        const set = (id, text) => { const el = document.getElementById(id); if (el) { if ('value' in el && el.tagName === 'TEXTAREA') el.value = text || ''; else el.textContent = text || ''; } };
                        set('background-host-message', data.hostMessage);
                        set('background-cron-url', data.cronUrl);
                        set('background-cron-command', data.cronCommand);
                    } catch (e) {
                        // The card stays as it is.
                    }
                }
                function copyBackgroundText(id) {
                    const el = document.getElementById(id);
                    const text = el.tagName === 'TEXTAREA' ? el.value : el.textContent;
                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(text).then(() => showToast('Copied', 'success'),
                            () => showToast('Select the text and copy it', ''));
                    } else {
                        showToast('Select the text and copy it', '');
                    }
                }
                async function runBackgroundOnce(btn) {
                    btn.disabled = true;
                    const label = btn.textContent;
                    btn.textContent = 'Running…';
                    try {
                        const response = await postWithCsrf(adminUrl, 'action=run_background');
                        showToast(response.ok ? 'Background checks finished' : 'Background checks failed', response.ok ? 'success' : 'error');
                    } catch (e) {
                        showToast('Lost connection while running. Checking what completed…', '');
                    } finally {
                        btn.disabled = false;
                        btn.textContent = label;
                        loadBackgroundChecks();
                    }
                }
                </script>

                <div class="card" id="monitoring-card">
                    <div class="card-header">
                        <div class="card-title">Uptime monitoring</div>
                    </div>
                    <div class="card-body">
                        <p class="form-help" style="margin-bottom: 0.75rem;">
                            If you use an uptime service (UptimeRobot, Uptime Kuma, Better Stack and the like),
                            give it this address. It answers &ldquo;ok&rdquo; while this server can take payments
                            and an error (HTTP 503) when it cannot, so the service can warn you before a customer does.
                        </p>
                        <div class="form-group">
                            <label class="form-label">Address to check</label>
                            <code id="monitoring-public-url" style="display: block; background: rgba(0,0,0,0.2); padding: 0.75rem; border-radius: 8px; font-size: 0.9rem; word-break: break-all; user-select: all;">&hellip;</code>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Private link with details</label>
                            <p class="form-help" style="margin-bottom: 0.5rem;">
                                Shows which check is failing and when background tasks last ran. It does not show
                                your balance or your recovery phrase, but keep it to yourself and your monitoring service.
                            </p>
                            <code id="monitoring-private-url" style="display: none; background: rgba(0,0,0,0.2); padding: 0.75rem; border-radius: 8px; font-size: 0.9rem; word-break: break-all; user-select: all; margin-bottom: 0.5rem;"></code>
                            <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
                                <button class="btn btn-secondary" type="button" id="btn-monitoring-create" onclick="rotateHealthKey()">Create private link</button>
                                <button class="btn btn-secondary" type="button" id="btn-monitoring-remove" onclick="deleteHealthKey()" style="display: none;">Remove private link</button>
                            </div>
                        </div>
                    </div>
                </div>
                <script>
                function renderMonitoring(data) {
                    document.getElementById('monitoring-public-url').textContent = data.publicUrl || '';
                    const priv = document.getElementById('monitoring-private-url');
                    priv.textContent = data.privateUrl || '';
                    priv.style.display = data.privateUrl ? 'block' : 'none';
                    document.getElementById('btn-monitoring-create').textContent =
                        data.privateUrl ? 'Replace private link' : 'Create private link';
                    document.getElementById('btn-monitoring-remove').style.display = data.privateUrl ? '' : 'none';
                }
                async function loadMonitoring() {
                    try {
                        const response = await fetch(`${adminUrl}?api=monitoring`);
                        if (response.ok) renderMonitoring(await response.json());
                    } catch (e) {
                        // The card stays as it is.
                    }
                }
                async function rotateHealthKey() {
                    const replacing = document.getElementById('monitoring-private-url').textContent !== '';
                    if (replacing && !confirm('The current private link will stop working. Continue?')) return;
                    const response = await postWithCsrf(adminUrl, 'action=rotate_health_key');
                    const result = await response.json().catch(() => ({}));
                    if (!response.ok) { showToast(result.error || 'Could not create the link', 'error'); return; }
                    renderMonitoring({ publicUrl: document.getElementById('monitoring-public-url').textContent, privateUrl: result.privateUrl });
                    showToast(replacing ? 'New private link created' : 'Private link created', 'success');
                }
                async function deleteHealthKey() {
                    if (!confirm('Remove the private link? Services using it will get an error.')) return;
                    const response = await postWithCsrf(adminUrl, 'action=delete_health_key');
                    if (!response.ok) { showToast('Could not remove the link', 'error'); return; }
                    renderMonitoring({ publicUrl: document.getElementById('monitoring-public-url').textContent, privateUrl: null });
                    showToast('Private link removed', 'success');
                }
                </script>

                <?php $cpsUpdate = UpdateCheck::status(); ?>
                <div style="text-align: center; padding: 1.5rem 0; color: var(--text-muted); font-size: 0.8rem;">
                    <?php if ($cpsUpdate['outdated']): ?>
                        <?php
                        // A security release and a feature release must not look the
                        // same, or the loud one stops being loud.
                        $sev = $cpsUpdate['unsupported'] || $cpsUpdate['severity'] === 'security'
                            ? ['#b3261e', 'Security update available']
                            : ($cpsUpdate['severity'] === 'important'
                                ? ['#a36a00', 'Important update available']
                                : ['var(--text-secondary)', 'Update available']);
                        ?>
                        <div style="color: <?php echo $sev[0]; ?>; font-weight: 600; margin-bottom: 0.35rem;">
                            <?php echo $sev[1]; ?>: v<?php echo htmlspecialchars($cpsUpdate['latest'], ENT_QUOTES); ?>
                            <?php if ($cpsUpdate['unsupported']): ?>
                                &middot; this version is no longer supported
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($cpsUpdate['notes'])): ?>
                            <div style="margin-bottom: 0.35rem;"><?php echo htmlspecialchars($cpsUpdate['notes'], ENT_QUOTES); ?></div>
                        <?php endif; ?>
                    <?php endif; ?>
                    CashuPayServer v<?php echo CASHUPAY_VERSION; ?> &middot;
                    <a href="<?php echo htmlspecialchars($cpsUpdate['url'] ?: 'https://github.com/jooray/cashupayserver/releases', ENT_QUOTES); ?>"
                       target="_blank" rel="noopener"
                       style="color: var(--text-secondary); text-decoration: none;"><?php echo $cpsUpdate['outdated'] ? 'How to upgrade' : 'Releases'; ?></a>
                    <?php $updateUrlProblem = UpdateCheck::endpointProblem(); ?>
                    <?php if ($updateUrlProblem !== null): ?>
                        <div style="margin-top: 0.6rem; padding: 0.5rem 0.75rem; border-radius: 8px; background: rgba(246,173,85,0.12); color: #f6ad55; font-size: 0.8rem; text-align: left;">
                            <?php echo htmlspecialchars($updateUrlProblem, ENT_QUOTES); ?>
                        </div>
                    <?php endif; ?>
                    <div style="margin-top: 0.6rem; display: flex; gap: 0.4rem; align-items: flex-start; justify-content: center; text-align: left; max-width: 34rem; margin-left: auto; margin-right: auto;">
                        <input type="checkbox" id="update-check-enabled" <?php echo UpdateCheck::enabled() ? 'checked' : ''; ?>
                               onchange="saveUpdateCheck(this.checked)" style="width: 16px; height: 16px; margin-top: 0.15rem; flex: 0 0 auto;">
                        <label for="update-check-enabled" style="cursor: pointer;">
                            Tell me when a new version is released. Fetches
                            <?php echo htmlspecialchars(UpdateCheck::endpoint(), ENT_QUOTES); ?> a few times a day.
                            It sends nothing about this server, not even which version it runs; like any
                            web request, the site sees this server's address. Nothing is ever installed
                            for you. The same file can carry a signed emergency notice from the
                            developers: if this version has a serious security hole, the server shuts
                            itself down until you upgrade it.
                        </label>
                    </div>
                </div>
                <script>
                // postWithCsrf is defined further down the page; the handler only runs
                // on a click, by which time it exists.
                async function saveUpdateCheck(enabled) {
                    try {
                        await postWithCsrf(window.location.pathname,
                            new URLSearchParams({ action: 'save_update_check', enabled: enabled ? '1' : '' }));
                    } catch (e) { /* saved on the next click; never block the page over a toggle */ }
                }
                </script>
            </div>
        </main>

        <!-- Navigation -->
        <nav class="nav">
            <button class="nav-item active" data-view="dashboard">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
                    <polyline points="9 22 9 12 15 12 15 22"></polyline>
                </svg>
                Home
            </button>
            <button class="nav-item" data-view="invoices">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                    <line x1="16" y1="13" x2="8" y2="13"></line>
                    <line x1="16" y1="17" x2="8" y2="17"></line>
                </svg>
                Invoices
            </button>
            <button class="nav-item" data-view="stores">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
                    <path d="M9 22V12h6v10"></path>
                </svg>
                Store
            </button>
            <button class="nav-item" data-view="settings">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="3"></circle>
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                </svg>
                Settings
            </button>
        </nav>
    </div>

    <!-- Modals -->
    <div class="modal-overlay" id="modal-withdraw">
        <div class="modal">
            <div class="modal-handle"></div>
            <div class="modal-title">Withdraw to Lightning</div>

            <div class="form-group">
                <label class="form-label">Destination</label>
                <input type="text" class="form-input" id="withdraw-address"
                       placeholder="user@wallet.com or lnbc1..." oninput="handleDestinationInput()">
                <p class="form-help" id="withdraw-destination-help">Lightning address or BOLT-11 invoice</p>
            </div>

            <div class="form-group" id="withdraw-amount-group">
                <label class="form-label">Amount (<span class="unit-label">SAT</span>)</label>
                <div style="display: flex; gap: 0.5rem;">
                    <input type="number" class="form-input" id="withdraw-amount"
                           placeholder="0" min="1" step="1" style="flex: 1;">
                    <button type="button" class="btn btn-secondary" id="btn-withdraw-max" onclick="withdrawMax()">Max</button>
                </div>
                <p class="form-help" id="withdraw-amount-fiat-equiv" style="display: none;"></p>
                <p class="form-help">Available: <span id="withdraw-available">0</span><span id="withdraw-max-with-donation"></span></p>
            </div>

            <div class="form-group" style="padding: 0.75rem; background: rgba(247, 147, 26, 0.1); border-radius: 12px; border: 1px solid rgba(247, 147, 26, 0.2);">
                <label style="display: flex; align-items: flex-start; gap: 0.75rem; cursor: pointer;">
                    <input type="checkbox" id="withdraw-donate" checked style="width: 20px; height: 20px; margin-top: 0.1rem;" onchange="updateWithdrawInfo()">
                    <span>
                        <span style="display: block; font-weight: 500;">Support CashuPayServer</span>
                        <span style="display: block; font-size: 0.85rem; color: var(--text-secondary); margin-top: 0.25rem;">
                            Donate <?php echo CASHUPAY_DONATION_PERCENT; ?>% (<span id="donate-amount">0</span> <span class="unit-label">SAT</span>) to help with development
                        </span>
                    </span>
                </label>
            </div>

            <button class="btn btn-full" id="btn-confirm-withdraw">Withdraw</button>
            <button class="btn btn-secondary btn-full" style="margin-top: 0.5rem;" onclick="closeModal('modal-withdraw')">Cancel</button>
        </div>
    </div>

    <!-- Re-display a token that has already been handed out but not yet cashed in. -->
    <div class="modal-overlay" id="modal-token-view">
        <div class="modal">
            <div class="modal-handle"></div>
            <div class="modal-title">Your token</div>
            <p class="form-help" style="margin-bottom: 1rem;">
                This is the same token as before — showing it again does not create new money.
                It works until someone cashes it in.
            </p>
            <div style="text-align: center; font-size: 1.4rem; font-weight: 600; margin-bottom: 0.75rem;"
                 id="token-view-amount"></div>
            <div id="token-view-qr" style="display: flex; justify-content: center; margin-bottom: 1rem;"></div>
            <div class="form-group">
                <label class="form-label">Token</label>
                <textarea class="form-input" id="token-view-text" readonly rows="4"
                          style="font-family: monospace; font-size: 0.7rem; word-break: break-all;"></textarea>
            </div>
            <button class="btn btn-full" type="button" onclick="copyTokenView()">Copy token</button>
            <button class="btn btn-secondary btn-full" style="margin-top: 0.5rem;"
                    onclick="closeModal('modal-token-view')">Close</button>
        </div>
    </div>

    <div class="modal-overlay" id="modal-export">
        <div class="modal">
            <div class="modal-handle"></div>
            <div class="modal-title">Export Cashu Token</div>

            <div id="export-form">
                <div class="form-group">
                    <label class="form-label">Amount (<span class="unit-label">SAT</span>)</label>
                    <div style="display: flex; gap: 0.5rem;">
                        <input type="number" class="form-input" id="export-amount"
                               placeholder="0" min="1" step="1" style="flex: 1;" oninput="updateExportDonation()">
                        <button type="button" class="btn btn-secondary" id="btn-send-max" onclick="sendMax()">Max</button>
                    </div>
                    <p class="form-help">Available: <span id="export-available">0</span> <span class="unit-label">SAT</span></p>
                </div>

                <div class="form-group" style="padding: 0.75rem; background: rgba(247, 147, 26, 0.1); border-radius: 12px; border: 1px solid rgba(247, 147, 26, 0.2);">
                    <label style="display: flex; align-items: flex-start; gap: 0.75rem; cursor: pointer;">
                        <input type="checkbox" id="export-donate" checked style="width: 20px; height: 20px; margin-top: 0.1rem;" onchange="updateExportDonation()">
                        <span>
                            <span style="display: block; font-weight: 500;">Support CashuPayServer</span>
                            <span style="display: block; font-size: 0.85rem; color: var(--text-secondary); margin-top: 0.25rem;">
                                Donate <?php echo CASHUPAY_DONATION_PERCENT; ?>% (<span id="export-donate-amount">0</span> <span class="unit-label">SAT</span>) to help with development
                            </span>
                        </span>
                    </label>
                </div>

                <button class="btn btn-full" id="btn-confirm-export">Generate Token</button>
            </div>

            <div id="export-result" style="display: none;">
                <div class="modal-qr" id="export-qr"></div>
                <div class="token-display" id="export-token"></div>
                <button class="btn btn-full" id="btn-copy-token">Copy Token</button>
            </div>

            <button class="btn btn-secondary btn-full" style="margin-top: 0.5rem;" onclick="closeModal('modal-export')">Close</button>
        </div>
    </div>

    <div class="modal-overlay" id="modal-apikey">
        <div class="modal">
            <div class="modal-handle"></div>
            <div class="modal-title" id="modal-apikey-title">Create API Key</div>
            <div id="modal-apikey-content"></div>
        </div>
    </div>

    <div class="modal-overlay" id="modal-request">
        <div class="modal">
            <div class="modal-handle"></div>
            <div class="modal-title">Request Payment</div>

            <div id="request-form">
                <div class="form-group">
                    <label class="form-label" id="request-amount-label" for="request-amount">Amount</label>
                    <div style="display: flex; gap: 0.5rem;">
                        <input type="number" class="form-input" id="request-amount"
                               placeholder="100" min="1" step="1" style="flex: 1; min-width: 0;">
                        <select class="form-input" id="request-currency" aria-label="Currency"
                                style="width: auto; flex: 0 0 auto;"></select>
                    </div>
                    <p class="form-help" id="request-conversion" aria-live="polite" style="display: none; margin-top: 0.4rem;"></p>
                </div>

                <div class="form-group">
                    <label class="form-label">Description (optional)</label>
                    <input type="text" class="form-input" id="request-memo"
                           placeholder="Payment for...">
                </div>

                <button class="btn btn-full" id="btn-generate-request">Go to Checkout</button>
            </div>

            <button class="btn btn-secondary btn-full" style="margin-top: 0.5rem;" onclick="closeModal('modal-request')">Cancel</button>
        </div>
    </div>

    <div class="modal-overlay" id="modal-store">
        <div class="modal">
            <div class="modal-handle"></div>
            <div class="modal-title" id="store-modal-title">Store Details</div>
            <div id="store-modal-content"></div>
        </div>
    </div>

    <div class="modal-overlay" id="modal-change-password">
        <div class="modal">
            <div class="modal-handle"></div>
            <div class="modal-title">Change password</div>
            <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                Every other device is logged out when the password changes.
            </p>
            <div class="form-group">
                <input type="password" class="form-input" id="current-password" autocomplete="current-password"
                       placeholder="Current password">
            </div>
            <div class="form-group">
                <input type="password" class="form-input" id="new-password" autocomplete="new-password"
                       placeholder="New password (at least 8 characters)">
            </div>
            <div class="form-group">
                <input type="password" class="form-input" id="confirm-password" autocomplete="new-password"
                       placeholder="Repeat the new password">
            </div>
            <button class="btn btn-full" id="btn-save-password">Change password</button>
            <button class="btn btn-secondary btn-full" style="margin-top: 0.5rem;" onclick="closeModal('modal-change-password')">Cancel</button>
        </div>
    </div>

    <div class="modal-overlay" id="modal-pin-setup">
        <div class="modal">
            <div class="modal-handle"></div>
            <div class="modal-title">Set PIN</div>
            <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                A 4-digit PIN that covers the dashboard on this device. It is not a password:
                anyone who can use this browser can still reach your account. Log out when you
                leave the device unattended.
            </p>

            <div class="form-group">
                <input type="password" class="form-input" id="new-pin" maxlength="4"
                       placeholder="Enter 4-digit PIN" pattern="[0-9]{4}">
            </div>

            <div class="form-group">
                <input type="password" class="form-input" id="confirm-pin" maxlength="4"
                       placeholder="Confirm PIN" pattern="[0-9]{4}">
            </div>

            <button class="btn btn-full" id="btn-save-pin">Save PIN</button>
            <button class="btn btn-secondary btn-full" style="margin-top: 0.5rem;" onclick="closeModal('modal-pin-setup')">Cancel</button>
        </div>
    </div>

    <!-- Toast -->
    <div class="toast" id="toast"></div>

    <!-- Mint Discovery Modal -->
    <div id="mint-discovery-modal" class="modal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.7); z-index: 1100; justify-content: center; align-items: center;">
        <div class="modal-content" style="max-width: 700px; max-height: 85vh; overflow: hidden; display: flex; flex-direction: column; background: var(--card-bg); border-radius: 12px; padding: 1.5rem;">
            <div class="modal-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                <h3 style="margin: 0;">Discover Mints</h3>
                <button type="button" onclick="closeMintDiscoveryModal()" style="background: none; border: none; font-size: 1.5rem; cursor: pointer; color: var(--text);">&times;</button>
            </div>

            <div style="background: rgba(237, 137, 54, 0.15); border: 1px solid rgba(237, 137, 54, 0.4); border-radius: 8px; padding: 1rem; margin-bottom: 1rem;">
                <p style="font-size: 0.85rem; color: var(--warning); margin: 0 0 0.75rem 0; line-height: 1.5;">
                    Audit data is provided by independent third parties to help assess a mint's reliability over time. However, these results are informational only and do not guarantee the safety, solvency, or trustworthiness of any mint. Always conduct your own research and ensure you trust the mint operator before using their services. To be sure, run your own mint, this is the Bitcoin way!
                </p>
                <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer;">
                    <input type="checkbox" id="mint-disclaimer-checkbox" onchange="onMintDisclaimerChange(this)" style="width: 18px; height: 18px;">
                    <span style="font-size: 0.85rem; color: var(--warning);">I understand the above</span>
                </label>
            </div>

            <div id="mint-discovery-status" style="font-size: 0.85rem; color: var(--text-secondary); margin-bottom: 1rem;">
                Loading mints from Nostr...
            </div>

            <div style="display: flex; gap: 0.5rem; margin-bottom: 1rem;">
                <input type="text" id="mint-discovery-search" class="form-input" placeholder="Search mints..." style="flex: 1;" onkeyup="filterDiscoveredMints()">
                <select id="mint-discovery-unit-filter" class="form-input" style="width: auto;" onchange="filterDiscoveredMints()">
                    <option value="">All units</option>
                    <option value="sat">SAT</option>
                    <option value="eur">EUR</option>
                    <option value="usd">USD</option>
                </select>
                <button type="button" class="btn btn-secondary" onclick="startMintDiscovery()" style="white-space: nowrap;">Refresh</button>
            </div>

            <div id="mint-discovery-list" style="flex: 1; overflow-y: auto; max-height: 400px;">
                <p style="color: var(--text-secondary); font-size: 0.9rem; text-align: center; padding: 2rem;">
                    Loading...
                </p>
            </div>

            <div id="mint-discovery-loading" style="display: none; text-align: center; padding: 2rem;">
                <div class="spinner" style="width: 40px; height: 40px; border: 3px solid var(--border); border-top-color: var(--accent); border-radius: 50%; animation: spin 1s linear infinite; margin: 0 auto;"></div>
                <p style="margin-top: 1rem; color: var(--text-secondary);">Connecting to Nostr relays...</p>
            </div>
        </div>
    </div>

    <script src="<?php echo htmlspecialchars(Urls::asset('js/mint-discovery.bundle.js')); ?>"></script>
    <script src="<?php echo htmlspecialchars(Urls::asset('js/vendor/qrcode-generator.js')); ?>"></script>
    <script src="<?php echo htmlspecialchars(Urls::asset('js/qr-canvas.js')); ?>"></script>
    <!-- Sets window.bcur = { UR, UREncoder } for the animated QR codes. -->
    <script src="<?php echo htmlspecialchars(Urls::asset('js/vendor/bc-ur.bundle.js')); ?>"></script>
    <script src="<?php echo htmlspecialchars(Urls::asset('js/animated-qr.js')); ?>"></script>
    <script>
        // WordPress mode - skip lock screen
        const isWordPressMode = <?php echo Urls::isWordPress() ? 'true' : 'false'; ?>;
        const adminUrl = <?php echo json_encode(Urls::admin()); ?>;
        const setupUrl = <?php echo json_encode(Urls::setup()); ?>;

        // URL mode config (embedded from PHP)
        const urlModeConfig = {
            isWordPress: <?php echo json_encode(Urls::isWordPress()); ?>,
            currentMode: <?php echo json_encode(Config::getUrlMode()); ?>,
            baseUrl: <?php echo json_encode(Urls::siteBase()); ?>
        };

        // State
        let isAuthenticated = false;
        let pin = '';
        let dashboardData = null;

        // Animated export QR currently on screen, so its timer can be stopped on close.
        let activeAnimatedQr = null;

        // Local Storage Keys
        const STORAGE_PIN = 'cashupay_pin';
        const STORAGE_AUTH = 'cashupay_auth';

        // M2: CSRF token helper - reads from meta tag dynamically
        function getCsrfToken() {
            return document.querySelector('meta[name="csrf-token"]')?.content || '';
        }

        // Server URL for e-commerce integration
        let serverUrl = <?php echo json_encode(Urls::server()); ?>;

        // WordPress logout destination, when running as a plugin.
        const WP_LOGOUT_URL = <?php echo json_encode(
            Urls::isWordPress() && function_exists('wp_logout_url') ? wp_logout_url() : null
        ); ?>;

        // Helper for POST requests with CSRF token
        async function postWithCsrf(url, body) {
            return fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': getCsrfToken()
                },
                body: body
            });
        }

        // Decimals of a unit's smallest amount. Mirrors Config::unitDecimals() on the
        // server: sat/msat and currencies without cents (yen, won, …) are whole numbers,
        // btc counts satoshis, everything else cents.
        const ZERO_DECIMAL_UNITS = <?php echo json_encode(Config::ZERO_DECIMAL_UNITS); ?>;
        function unitDecimals(unit) {
            const u = (unit || 'sat').toLowerCase();
            if (ZERO_DECIMAL_UNITS.includes(u)) return 0;
            if (u === 'btc') return 8;
            return 2;
        }

        // Format amount for display based on unit (handles decimals)
        function formatAmount(amount, unit) {
            const d = unitDecimals(unit);
            if (d === 0) {
                return Math.floor(amount).toLocaleString();
            }
            return (amount / 10 ** d).toLocaleString(undefined, {
                minimumFractionDigits: Math.min(d, 2),
                maximumFractionDigits: d
            });
        }

        // Parse user input to smallest unit (handles decimals)
        function parseAmount(value, unit) {
            const d = unitDecimals(unit);
            const num = parseFloat(value) || 0;
            return d === 0 ? Math.floor(num) : Math.round(num * 10 ** d);
        }

        // A smallest-unit amount as the value of a number input
        function toInputValue(amount, unit) {
            const d = unitDecimals(unit);
            return d === 0 ? String(amount) : (amount / 10 ** d).toFixed(d);
        }

        // The step (and minimum) of a number input for this unit: one smallest unit
        function inputStep(unit) {
            const d = unitDecimals(unit);
            return d === 0 ? '1' : (1 / 10 ** d).toFixed(d);
        }

        // Check if unit is fiat (needs decimal display)
        function isFiatUnit(unit) {
            const u = (unit || 'sat').toLowerCase();
            return u !== 'sat' && u !== 'msat';
        }

        // Initialize
        document.addEventListener('DOMContentLoaded', () => {
            checkAuth();
            setupEventListeners();
        });

        // Check authentication state
        function checkAuth() {
            if (isWordPressMode) {
                showApp();
                return;
            }

            const storedAuth = localStorage.getItem(STORAGE_AUTH);
            const storedPin = localStorage.getItem(STORAGE_PIN);

            if (storedAuth === 'true') {
                // Check if we have a PIN set
                if (storedPin) {
                    showLockScreen();
                } else {
                    // No PIN, show password entry
                    document.getElementById('pin-pad').style.display = 'none';
                    document.getElementById('pin-dots').style.display = 'none';
                    document.querySelector('.lock-subtitle').textContent = 'Enter your password';
                    showLockScreen();
                }
            } else {
                // Not authenticated, show password entry
                document.getElementById('pin-pad').style.display = 'none';
                document.getElementById('pin-dots').style.display = 'none';
                document.querySelector('.lock-subtitle').textContent = 'Enter your password';
                showLockScreen();
            }
        }

        function showLockScreen() {
            document.getElementById('lock-screen').classList.remove('hidden');
            document.getElementById('app').classList.remove('visible');
        }

        async function showApp() {
            document.getElementById('lock-screen').classList.add('hidden');
            document.getElementById('app').classList.add('visible');
            isAuthenticated = true;
            localStorage.setItem(STORAGE_AUTH, 'true');

            // Check for store_created parameter from setup.php redirect
            const urlParams = new URLSearchParams(window.location.search);
            const createdStoreId = urlParams.get('store_created');

            if (createdStoreId) {
                // Set as current store so it gets selected
                currentStoreId = createdStoreId;
                localStorage.setItem('selectedStoreId', createdStoreId);

                // Clean up URL
                window.history.replaceState({}, document.title, window.location.pathname);
            }

            await loadDashboard();
            startDashboardRefresh();

            // Show success toast after dashboard loaded
            if (createdStoreId) {
                showToast('Store created successfully!', 'success');
            }
        }

        // PIN handling
        function handlePinInput(key) {
            const dots = document.querySelectorAll('.pin-dot');

            if (key === 'back') {
                pin = pin.slice(0, -1);
            } else if (pin.length < 4) {
                pin += key;
            }

            // Update dots
            dots.forEach((dot, i) => {
                dot.classList.toggle('filled', i < pin.length);
                dot.classList.remove('error');
            });

            // Check PIN when complete
            if (pin.length === 4) {
                const storedPin = localStorage.getItem(STORAGE_PIN);
                if (pin === storedPin) {
                    showApp();
                } else {
                    // Wrong PIN
                    dots.forEach(dot => dot.classList.add('error'));
                    setTimeout(() => {
                        pin = '';
                        dots.forEach(dot => {
                            dot.classList.remove('filled', 'error');
                        });
                    }, 500);
                }
            }
        }

        // Event Listeners
        function setupEventListeners() {
            // PIN pad
            document.querySelectorAll('.pin-key').forEach(key => {
                key.addEventListener('click', () => {
                    const value = key.dataset.key;
                    if (value) handlePinInput(value);
                });
            });

            // Password login
            document.getElementById('password-submit').addEventListener('click', async () => {
                const password = document.getElementById('password-input').value;
                try {
                    const send = () => fetch(adminUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-CSRF-Token': getCsrfToken()
                        },
                        body: `action=login&password=${encodeURIComponent(password)}`
                    });
                    let response = await send();
                    if (response.status === 403) {
                        // The page outlived its session: take the fresh token and retry once.
                        const expired = await response.json().catch(() => ({}));
                        const metaTag = document.querySelector('meta[name="csrf-token"]');
                        if (expired.csrfToken && metaTag) {
                            metaTag.content = expired.csrfToken;
                            response = await send();
                        }
                    }

                    if (response.ok) {
                        const data = await response.json();

                        // Update CSRF token after login
                        if (data.csrfToken) {
                            const metaTag = document.querySelector('meta[name="csrf-token"]');
                            if (metaTag) {
                                metaTag.content = data.csrfToken;
                            }
                        }

                        showApp();
                    } else {
                        showToast('Invalid password', 'error');
                    }
                } catch (e) {
                    showToast('Login failed', 'error');
                }
            });

            document.getElementById('password-input').addEventListener('keypress', (e) => {
                if (e.key === 'Enter') {
                    document.getElementById('password-submit').click();
                }
            });

            // Navigation
            document.querySelectorAll('.nav-item').forEach(item => {
                item.addEventListener('click', () => {
                    const view = item.dataset.view;
                    switchView(view);
                });
            });

            // Store selector
            document.getElementById('store-select').addEventListener('change', onStoreSelectChange);

            // Header buttons
            // Refresh shows the saved figures at once, then checks with the mint (the same
            // background run "Run background tasks now" starts: pending payments, tokens
            // and withdrawals) and shows the result. Reloading local figures alone never
            // noticed anything the mint knew and this server did not.
            const refreshBtn = document.getElementById('refresh-btn');
            refreshBtn.addEventListener('click', async () => {
                if (refreshBtn.disabled) return;
                refreshBtn.disabled = true;
                try {
                    await loadDashboard();
                    await postWithCsrf(adminUrl, 'action=run_background').catch(() => null);
                    await loadDashboard();
                } catch (e) {
                    // loadDashboard reports its own failures.
                } finally {
                    refreshBtn.disabled = false;
                }
            });
            initBackupControls();

            const runBackgroundBtn = document.getElementById('run-background-btn');
            if (runBackgroundBtn) {
                runBackgroundBtn.addEventListener('click', async () => {
                    runBackgroundBtn.disabled = true;
                    const label = runBackgroundBtn.textContent;
                    runBackgroundBtn.textContent = 'Running…';
                    try {
                        // run_background is a POST action, not a `?api=` read endpoint.
                        // Sending it as a query parameter landed in the GET dispatcher,
                        // which does not know it, so the button answered "Unknown action".
                        const response = await postWithCsrf(adminUrl, 'action=run_background');
                        if (!response.ok) {
                            const body = await response.json().catch(() => ({}));
                            showToast(body.error || `Background tasks failed (HTTP ${response.status})`, 'error');
                        } else {
                            showToast('Background tasks finished', 'success');
                        }
                    } catch (e) {
                        // The connection dropped. The server keeps going regardless — the
                        // handler sets ignore_user_abort — so the work has most likely
                        // been done; reloading shows what actually happened rather than
                        // leaving a raw browser error on screen.
                        showToast('Lost connection while running. Checking what completed…', '');
                    }

                    try {
                        await loadDashboard();
                    } catch (e) {
                        // Nothing more we can do here; the next refresh will pick it up.
                    } finally {
                        runBackgroundBtn.disabled = false;
                        runBackgroundBtn.textContent = label;
                    }
                });
            }
            document.getElementById('lock-btn').addEventListener('click', lock);

            // Balance actions
            document.getElementById('btn-withdraw').addEventListener('click', () => openModal('modal-withdraw'));
            document.getElementById('btn-export').addEventListener('click', () => openModal('modal-export'));
            document.getElementById('btn-request').addEventListener('click', () => openModal('modal-request'));
            document.getElementById('btn-new-invoice').addEventListener('click', () => openModal('modal-request'));

            // Withdraw modal
            document.getElementById('btn-confirm-withdraw').addEventListener('click', handleWithdraw);
            document.getElementById('withdraw-amount').addEventListener('input', updateWithdrawInfo);

            // Export modal
            document.getElementById('btn-confirm-export').addEventListener('click', () => handleExport());
            document.getElementById('btn-copy-token').addEventListener('click', copyToken);

            // Request modal
            document.getElementById('btn-generate-request').addEventListener('click', handleGenerateRequest);
            document.getElementById('request-currency').addEventListener('change', updateRequestCurrency);
            document.getElementById('request-amount').addEventListener('input', scheduleRequestPreview);

            // Settings
            document.getElementById('btn-save-auto-melt').addEventListener('click', saveAutoMelt);
            document.getElementById('btn-save-exchange-settings').addEventListener('click', saveExchangeSettings);
            document.getElementById('btn-set-pin').addEventListener('click', () => openModal('modal-pin-setup'));
            document.getElementById('btn-save-pin').addEventListener('click', savePin);
            document.getElementById('btn-logout').addEventListener('click', logout);
            if (document.getElementById('proxy-card')) {
                document.querySelectorAll('input[name="proxy-mode"]').forEach(r => r.addEventListener('change', () => {
                    document.getElementById('proxy-custom').style.display = r.value === 'custom' && r.checked ? '' : 'none';
                }));
                document.getElementById('btn-save-proxy').addEventListener('click', saveProxySettings);
            }
            if (document.getElementById('btn-change-password')) {
                document.getElementById('btn-change-password').addEventListener('click', () => openModal('modal-change-password'));
                document.getElementById('btn-save-password').addEventListener('click', changePassword);
                document.getElementById('btn-logout-everywhere').addEventListener('click', logoutEverywhere);
            }

            // URL Mode settings (standalone only)
            if (document.getElementById('btn-detect-url-mode')) {
                document.getElementById('btn-detect-url-mode').addEventListener('click', detectUrlMode);
                document.getElementById('btn-save-url-mode').addEventListener('click', saveUrlMode);
                // Set radio button to saved mode (no auto-detection, user clicks Recheck if needed)
                initUrlModeSettings();
            }

            // Stores
            document.getElementById('btn-create-store').addEventListener('click', () => {
                window.location.href = setupUrl + '?mode=add_store';
            });

            // Store Settings
            document.getElementById('btn-edit-store').addEventListener('click', () => {
                if (currentStoreId) {
                    const store = dashboardData?.stores?.find(s => s.id === currentStoreId);
                    if (store) showStoreDetails(currentStoreId, store.name);
                }
            });
            document.getElementById('btn-create-api-key').addEventListener('click', () => {
                if (currentStoreId) {
                    createApiKey(currentStoreId);
                }
            });
            document.getElementById('btn-delete-store').addEventListener('click', () => {
                if (currentStoreId) {
                    deleteStore(currentStoreId);
                }
            });

            // Change mint / unit (warns before stranding the current balance)
            document.getElementById('btn-change-mint').addEventListener('click', () => {
                const ed = document.getElementById('mint-change-editor');
                document.getElementById('edit-mint-url').value = document.getElementById('store-settings-mint').textContent.trim().replace(/^-$/, '');
                document.getElementById('edit-mint-unit').value = (document.getElementById('store-settings-unit').textContent.trim() || 'SAT').toLowerCase();
                ed.style.display = ed.style.display === 'none' ? 'block' : 'none';
            });
            document.getElementById('btn-cancel-mint-change').addEventListener('click', () => {
                document.getElementById('mint-change-editor').style.display = 'none';
            });
            document.getElementById('btn-save-mint-change').addEventListener('click', () => saveMintChange(false));

            // Stranded-fund recovery (funds left behind by a past mint/unit change)
            document.getElementById('btn-scan-stranded').addEventListener('click', scanStrandedFunds);
            document.getElementById('btn-stranded-manual').addEventListener('click', () => {
                const mint = document.getElementById('stranded-manual-mint').value.trim();
                const unit = (document.getElementById('stranded-manual-unit').value.trim() || 'sat');
                if (!mint) { showToast('Enter a mint URL', 'error'); return; }
                exportStrandedFunds({ mint_url: mint, unit: unit }, null);
            });

            // Modal close on overlay click
            document.querySelectorAll('.modal-overlay').forEach(overlay => {
                overlay.addEventListener('click', (e) => {
                    if (e.target === overlay) {
                        overlay.classList.remove('visible');
                    }
                });
            });
        }

        // View switching
        function switchView(view) {
            document.querySelectorAll('.view').forEach(v => v.classList.remove('active'));
            document.querySelectorAll('.nav-item').forEach(n => n.classList.remove('active'));

            document.getElementById(`view-${view}`).classList.add('active');
            document.querySelector(`[data-view="${view}"]`).classList.add('active');

            const titles = {
                dashboard: 'Dashboard',
                invoices: 'Invoices',
                stores: 'Store Settings',
                settings: 'Settings'
            };
            document.getElementById('header-text').textContent = titles[view];

            // Show/hide store selector based on view (hide on global settings)
            const storeSelector = document.getElementById('header-store-selector');
            if (view === 'settings') {
                storeSelector.style.display = 'none';
                if (document.getElementById('proxy-card')) loadProxySettings();
                loadDataFolder();
                loadAlertSettings();
                loadMonitoring();
                loadBackgroundChecks();
            } else {
                storeSelector.style.display = 'flex';
            }

            if (view === 'invoices') loadInvoices();
            if (view === 'stores') loadStoreSettings();
        }

        // Track currently selected store
        let currentStoreId = localStorage.getItem('selectedStoreId') || null;

        // Handle store selection change
        function onStoreSelectChange() {
            const select = document.getElementById('store-select');
            const value = select.value;

            // Handle "Create Store" option
            if (value === '__create__') {
                // Reset to previous selection
                if (currentStoreId) {
                    select.value = currentStoreId;
                } else if (dashboardData?.stores?.length > 0) {
                    select.value = dashboardData.stores[0].id;
                }
                // Redirect to setup in add_store mode
                window.location.href = setupUrl + '?mode=add_store';
                return;
            }

            currentStoreId = value || null;
            if (currentStoreId) {
                localStorage.setItem('selectedStoreId', currentStoreId);
            } else {
                localStorage.removeItem('selectedStoreId');
            }
            loadDashboard();

            // If on store settings view, reload store settings
            if (document.getElementById('view-stores').classList.contains('active')) {
                loadStoreSettings();
            }
            // If on invoices view, reload invoices
            if (document.getElementById('view-invoices').classList.contains('active')) {
                loadInvoices();
            }
        }

        // Populate store selector dropdown
        function updateStoreSelector(stores) {
            const select = document.getElementById('store-select');
            const previousValue = select.value;

            select.innerHTML = '';

            if (!stores || stores.length === 0) {
                const emptyOpt = document.createElement('option');
                emptyOpt.value = '';
                emptyOpt.textContent = 'No stores configured';
                select.appendChild(emptyOpt);
            } else {
                stores.forEach(store => {
                    const opt = document.createElement('option');
                    opt.value = store.id;
                    opt.textContent = store.name + (store.isConfigured ? '' : ' (not configured)');
                    select.appendChild(opt);
                });
            }

            // Add "Create Store" option
            const createOpt = document.createElement('option');
            createOpt.value = '__create__';
            createOpt.textContent = '+ Create Store';
            select.appendChild(createOpt);

            select.disabled = false;

            // Restore selection or select first store
            if (currentStoreId && stores && stores.find(s => s.id === currentStoreId)) {
                select.value = currentStoreId;
            } else if (stores && stores.length > 0) {
                select.value = stores[0].id;
                currentStoreId = stores[0].id;
                localStorage.setItem('selectedStoreId', currentStoreId);
            }
        }

        // Data loading
        // The admin is installable, so a loaded page can survive a deploy by days and
        // keep posting to endpoints that have moved. Every dashboard response carries the
        // server's version; the first one seen is the version this page was built for.
        let bootVersion = null;
        let reloadingForUpdate = false;

        function checkDeployedVersion(version) {
            if (!version) return;
            if (bootVersion === null) {
                bootVersion = version;
                return;
            }
            if (version === bootVersion || reloadingForUpdate) return;

            reloadingForUpdate = true;

            // A token on screen is bearer money the operator may be part-way through
            // handing over. Reloading it away lost a real 300 sat export during testing,
            // so when anything is open we ask instead of acting. (The earlier version
            // looked for the wrong CSS class, so this never triggered at all.)
            const modalOpen = !!document.querySelector('.modal-overlay.visible');

            const banner = document.createElement('div');
            banner.setAttribute('role', 'status');
            banner.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:9999;'
                + 'background:#f7931a;color:#1a202c;padding:0.85rem 1rem;text-align:center;'
                + 'font-weight:600;display:flex;gap:0.75rem;align-items:center;justify-content:center';

            const text = document.createElement('span');
            text.textContent = modalOpen
                ? `CashuPayServer was updated to ${version}. Finish what you are doing, then reload.`
                : `CashuPayServer was updated to ${version} — reloading…`;
            banner.appendChild(text);

            if (modalOpen) {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = 'Reload now';
                button.style.cssText = 'background:#1a202c;color:#fff;border:0;border-radius:6px;'
                    + 'padding:0.35rem 0.8rem;font-weight:600;cursor:pointer';
                button.addEventListener('click', () => window.location.reload());
                banner.appendChild(button);
            }

            document.body.appendChild(banner);

            if (!modalOpen) {
                setTimeout(() => window.location.reload(), 2500);
            }
        }

        /** A 401 from any admin call means the session is gone; show the password screen. */
        function handleUnauthorized() {
            if (reloadingForUpdate) return true;
            try { localStorage.removeItem('cashupay_pin'); } catch (e) {}
            window.location.reload();
            return true;
        }

        // Background work settles payments, transfers and webhooks while the operator is
        // looking at the dashboard. Without a refresh the page silently ages: a transfer
        // completed a minute ago still reads "waiting to be cashed in" until something is
        // clicked. Left open on a shop counter, that is the whole day.
        let dashboardRefreshTimer = null;

        function startDashboardRefresh() {
            if (dashboardRefreshTimer) return;
            dashboardRefreshTimer = setInterval(() => {
                if (!isAuthenticated) return;
                // Don't redraw the page under an open modal — a QR being scanned, a token
                // being copied or a form half-filled must survive a refresh tick.
                if (document.querySelector('.modal-overlay.visible')) return;
                // A backgrounded tab does not need to keep polling; the visibility
                // handler below catches it up the moment the operator returns.
                if (document.hidden) return;
                loadDashboard({ background: true });
            }, 20000);
        }

        // Coming back to the tab is exactly when stale numbers are most visible.
        document.addEventListener('visibilitychange', () => {
            if (document.hidden || !isAuthenticated) return;
            if (document.querySelector('.modal-overlay.visible')) return;
            loadDashboard();
        });

        async function loadDashboard(options = {}) {
            try {
                // Fetch with store_id if one is selected
                let url = adminUrl + '?api=dashboard';
                if (currentStoreId) {
                    url += `&store_id=${encodeURIComponent(currentStoreId)}`;
                }

                // The timed refresh is not the operator doing something: marked, it does
                // not keep an unattended dashboard's session alive (DS41 L-10).
                const response = await fetch(url, options.background === true
                    ? { headers: { 'X-CashuPay-Background': '1' } } : {});

                // The PIN gate is a convenience lock, not authentication. After the
                // absolute session timeout it "unlocks" into a dashboard whose every
                // request 401s, which reads as "Failed to load dashboard".
                if (response.status === 401 || response.status === 403) {
                    return handleUnauthorized();
                }

                // Handle stale store_id from localStorage (store deleted or new database)
                if (response.status === 404 && currentStoreId) {
                    currentStoreId = null;
                    localStorage.removeItem('selectedStoreId');
                    return loadDashboard(); // Retry without store_id
                }

                if (!response.ok) throw new Error('Failed to load');

                dashboardData = await response.json();
                // Defence in depth: the server already reduces units to [a-z0-9].
                if (dashboardData && typeof dashboardData.mintUnit === 'string'
                    && !/^[a-z0-9]{1,16}$/i.test(dashboardData.mintUnit)) {
                    dashboardData.mintUnit = 'unknown';
                }
                checkDeployedVersion(dashboardData.version);
                renderDiagnostics(dashboardData.diagnostics);

                // Update store selector with available stores
                updateStoreSelector(dashboardData.stores);

                // Handle case when no store is selected
                if (dashboardData.noStoreSelected) {
                    if (dashboardData.stores && dashboardData.stores.length > 0) {
                        // Auto-select the first store and reload
                        currentStoreId = dashboardData.stores[0].id;
                        localStorage.setItem('selectedStoreId', currentStoreId);
                        return loadDashboard();
                    } else {
                        // No stores configured
                        document.getElementById('balance-amount').textContent = '--';
                        document.getElementById('balance-unit').textContent = '';
                        document.querySelector('.balance-label').textContent = 'No stores configured';
                        document.getElementById('withdraw-available').textContent = '0';
                        document.getElementById('export-available').textContent = '0';
                        renderInvoices('recent-invoices', []);
                        renderTransfers('recent-transfers', []);
                        return;
                    }
                }

                // Verify the selected store still exists
                if (dashboardData.storeId) {
                    currentStoreId = dashboardData.storeId;
                    localStorage.setItem('selectedStoreId', currentStoreId);
                }

                const mintUnit = dashboardData.mintUnit || 'sat';
                const unitLabel = mintUnit.toUpperCase();

                // Update balance with proper decimal formatting
                document.getElementById('balance-amount').textContent =
                    formatAmount(dashboardData.balance ?? 0, mintUnit);
                document.getElementById('balance-unit').textContent = unitLabel;
                renderBalanceFiat();

                // Money handed out as tokens is not spendable, but it is not lost either.
                // Say so on the balance card: an operator upgrading from a version that
                // counted exported tokens as available otherwise just sees the number
                // drop and assumes something went wrong.
                // Money in tokens that have been handed out but not cashed in. It is not
                // spendable and not lost, so it gets its own quiet line rather than
                // shouting inside the balance card.
                let exportedNote = document.getElementById('exported-balance-note');
                if (!exportedNote) {
                    exportedNote = document.createElement('div');
                    exportedNote.id = 'exported-balance-note';
                    exportedNote.style.cssText = 'display: flex; align-items: baseline; gap: 0.4rem;'
                        + 'margin-top: 0.75rem; padding-top: 0.75rem;'
                        + 'border-top: 1px solid rgba(255,255,255,0.22);'
                        + 'font-size: 0.8rem; color: rgba(255,255,255,0.92);';
                    document.querySelector('.balance-card')?.appendChild(exportedNote);
                }
                const exported = dashboardData.exportedBalance ?? 0;
                if (exported > 0) {
                    exportedNote.innerHTML = '';
                    const value = document.createElement('strong');
                    value.textContent = `${formatAmount(exported, mintUnit)} ${unitLabel}`;
                    const rest = document.createElement('span');
                    rest.style.opacity = '0.85';
                    rest.textContent = ' in tokens waiting to be cashed in';
                    exportedNote.append(value, rest);
                    exportedNote.style.display = 'flex';
                } else {
                    exportedNote.style.display = 'none';
                }

                // Money a backup mint collected (a payment taken while the main mint was
                // down) is counted above, but each withdrawal comes from one mint. Say
                // where it is, so a smaller "Max" does not look like missing money.
                let accountsNote = document.getElementById('account-balances-note');
                if (!accountsNote) {
                    accountsNote = document.createElement('div');
                    accountsNote.id = 'account-balances-note';
                    accountsNote.style.cssText = 'margin-top: 0.5rem; font-size: 0.8rem; color: rgba(255,255,255,0.92);';
                    document.querySelector('.balance-card')?.appendChild(accountsNote);
                }
                const funded = dashboardData.accountBalances || [];
                if (funded.length > 1 || funded.some(a => !a.primary)) {
                    accountsNote.textContent = 'Held at: ' + funded.map(a =>
                        `${a.mint}${a.primary ? '' : ' (backup)'} ${formatAmount(a.balance, a.unit)} ${a.unit.toUpperCase()}`
                    ).join(' · ') + '. Each withdrawal is paid from one mint.';
                    accountsNote.style.display = '';
                } else {
                    accountsNote.style.display = 'none';
                }

                // Show mint status warning if unreachable
                const balanceLabel = document.querySelector('.balance-label');
                if (dashboardData.mintUnreachable) {
                    balanceLabel.innerHTML = 'Total Balance <span style="color: #f59e0b; font-size: 0.75rem;">(mint offline - cached)</span>';
                    // Disable withdraw/export buttons when mint is unreachable
                    document.querySelectorAll('.withdraw-btn, .export-btn').forEach(btn => {
                        btn.disabled = true;
                        btn.title = 'Mint is currently unreachable';
                    });
                } else {
                    balanceLabel.textContent = 'Total Balance';
                    document.querySelectorAll('.withdraw-btn, .export-btn').forEach(btn => {
                        btn.disabled = false;
                        btn.title = '';
                    });
                }

                // Update available amounts in modals with proper formatting
                document.getElementById('withdraw-available').textContent =
                    formatAmount(dashboardData.exportAvailable ?? 0, mintUnit);
                document.getElementById('export-available').textContent =
                    formatAmount(dashboardData.exportAvailable ?? 0, mintUnit);

                // Update unit labels in modals
                document.querySelectorAll('.unit-label').forEach(el => el.textContent = unitLabel);

                // Update auto-melt threshold unit label and value
                const thresholdLabel = document.getElementById('auto-melt-threshold-label');
                if (thresholdLabel) thresholdLabel.textContent = `Threshold (${unitLabel})`;

                // Update auto-melt settings (per-store)
                if (dashboardData.autoMelt) {
                    document.getElementById('auto-melt-address').value = dashboardData.autoMelt.address || '';
                    document.getElementById('auto-melt-enabled').checked = dashboardData.autoMelt.enabled;
                    // Format threshold for display (fiat needs decimal)
                    const thresholdInput = document.getElementById('auto-melt-threshold');
                    thresholdInput.value = toInputValue(dashboardData.autoMelt.threshold, mintUnit);
                    // Set input attributes for fiat
                    if (isFiatUnit(mintUnit)) {
                        thresholdInput.step = inputStep(mintUnit);
                        thresholdInput.min = inputStep(mintUnit);
                    } else {
                        thresholdInput.step = '1';
                        thresholdInput.min = '1';
                    }
                }

                // Render recent invoices and outgoing transfers
                renderInvoices('recent-invoices', dashboardData.invoices || []);
                renderTransfers('recent-transfers', dashboardData.transfers || []);

            } catch (e) {
                console.error(e);
                showToast('Failed to load dashboard', 'error');
            }
        }

        async function loadInvoices() {
            try {
                let url = adminUrl + '?api=invoices&limit=100';
                if (currentStoreId) {
                    url += `&store_id=${encodeURIComponent(currentStoreId)}`;
                }
                const response = await fetch(url);
                const invoices = await response.json();
                renderInvoices('all-invoices', invoices);
            } catch (e) {
                showToast('Failed to load invoices', 'error');
            }
        }

        async function loadStoreSettings() {
            const contentEl = document.getElementById('store-settings-content');
            const emptyEl = document.getElementById('store-settings-empty');

            if (!currentStoreId) {
                contentEl.style.display = 'none';
                emptyEl.style.display = 'block';
                return;
            }

            contentEl.style.display = 'block';
            emptyEl.style.display = 'none';

            try {
                // Load store details
                const response = await fetch(`${adminUrl}?api=stores`);
                const stores = await response.json();
                const store = stores.find(s => s.id === currentStoreId);

                if (!store) {
                    contentEl.style.display = 'none';
                    emptyEl.style.display = 'block';
                    return;
                }

                // Update store info display
                document.getElementById('store-settings-name').textContent = store.name;
                document.getElementById('store-settings-id').textContent = store.id;
                document.getElementById('store-settings-mint').textContent = store.mint_url || '-';
                document.getElementById('store-settings-unit').textContent = (store.mint_unit || 'sat').toUpperCase();

                // Load auto-melt settings from dashboard data
                if (dashboardData && dashboardData.autoMelt) {
                    const mintUnit = dashboardData.mintUnit || 'sat';
                    document.getElementById('auto-melt-address').value = dashboardData.autoMelt.address || '';
                    document.getElementById('auto-melt-enabled').checked = dashboardData.autoMelt.enabled;
                    const thresholdInput = document.getElementById('auto-melt-threshold');
                    thresholdInput.value = toInputValue(dashboardData.autoMelt.threshold, mintUnit);
                    // Update threshold label
                    document.querySelectorAll('.unit-label').forEach(el => {
                        el.textContent = mintUnit.toUpperCase();
                    });
                    // Set input attributes for fiat
                    if (isFiatUnit(mintUnit)) {
                        thresholdInput.step = inputStep(mintUnit);
                        thresholdInput.min = inputStep(mintUnit);
                    } else {
                        thresholdInput.step = '1';
                        thresholdInput.min = '1';
                    }
                }

                // Load exchange rate settings from store data
                document.getElementById('price-provider-primary').value = store.price_provider_primary || 'coingecko';
                document.getElementById('price-provider-secondary').value = store.price_provider_secondary || 'binance';
                document.getElementById('exchange-fee-percent').value = store.exchange_fee_percent || 0;
                document.getElementById('display-currency').value =
                    DASHBOARD_FIAT.includes(store.display_currency) ? store.display_currency : '';
                // A store holding a fiat unit already shows its balance in that unit.
                document.getElementById('display-currency-group').style.display = isFiatUnit(store.mint_unit) ? 'none' : '';

                // Load API keys
                loadStoreApiKeys();

            } catch (e) {
                console.error(e);
                showToast('Failed to load store settings', 'error');
            }
        }

        async function loadStoreApiKeys() {
            const container = document.getElementById('store-api-keys');
            if (!currentStoreId) {
                container.innerHTML = '<div class="empty-state"><p>No store selected</p></div>';
                return;
            }

            try {
                const response = await fetch(`${adminUrl}?api=api_keys&store_id=${encodeURIComponent(currentStoreId)}`);
                const keys = await response.json();

                if (!keys || keys.length === 0) {
                    container.innerHTML = `
                        <div class="empty-state">
                            <div class="empty-state-icon">🔑</div>
                            <p>No API keys yet</p>
                        </div>
                    `;
                    return;
                }

                container.innerHTML = keys.map(key => `
                    <div class="list-item">
                        <div class="list-icon" style="background: rgba(247, 147, 26, 0.2);">🔑</div>
                        <div class="list-content">
                            <div class="list-title">${escapeHtml(key.label || 'API Key')}</div>
                            <div class="list-subtitle">${apiKeyAccess(key)} · ID: ${key.id.substring(0, 8)}...</div>
                        </div>
                        <button class="btn btn-secondary" style="padding: 0.25rem 0.5rem; font-size: 0.75rem;" onclick="deleteApiKeyFromSettings('${key.id}')">Delete</button>
                    </div>
                `).join('');
            } catch (e) {
                container.innerHTML = '<div class="empty-state"><p>Failed to load API keys</p></div>';
            }
        }

        // Rendering
        function renderInvoices(containerId, invoices) {
            const container = document.getElementById(containerId);

            if (!invoices || invoices.length === 0) {
                container.innerHTML = `
                    <div class="empty-state">
                        <div class="empty-state-icon">📄</div>
                        <p>No invoices yet</p>
                    </div>
                `;
                return;
            }

            container.innerHTML = invoices.map(inv => {
                const statusClass = inv.status.toLowerCase();
                const icon = inv.status === 'Settled' ? '✓' :
                             ['New', 'Processing'].includes(inv.status) ? '⏳' : '✕';
                const date = new Date(inv.createdTime * 1000).toLocaleDateString();
                // The shop's own words first: what was sold, else its order number, else our id
                const orderId = inv.metadata?.orderId;
                const description = inv.metadata?.itemDesc || (orderId ? `Order ${orderId}` : '');

                return `
                    <div class="list-item">
                        <div class="list-icon ${statusClass}">${icon}</div>
                        <div class="list-content">
                            <div class="list-title">${description ? escapeHtml(description) : inv.id}</div>
                            <div class="list-subtitle">${date}${description ? ' · ' + inv.id : ''}</div>
                        </div>
                        <div class="list-amount">
                            <div class="list-amount-value">${escapeHtml(inv.amount)} ${escapeHtml(inv.currency)}</div>
                            <div class="list-amount-status ${statusClass}">${inv.status}</div>
                        </div>
                    </div>
                `;
            }).join('');
        }

        /**
         * Surface the things that otherwise only appear in error_log: a background
         * runner that has stopped, withdrawals whose outcome is unknown, invoices stuck
         * mid-mint, and webhook deliveries the shop never acknowledged.
         */
        function renderDiagnostics(diag) {
            const card = document.getElementById('diagnostics-card');
            const body = document.getElementById('diagnostics-body');
            if (!card || !body) return;

            // Not dismissible and not a toast: it stays until the server is fixed.
            const banner = document.getElementById('exposure-banner');
            if (banner) {
                if (diag && diag.databaseExposure) {
                    document.getElementById('exposure-banner-body').textContent = diag.databaseExposure;
                    banner.style.display = '';
                } else {
                    banner.style.display = 'none';
                }
            }

            const hasItems = diag && (diag.needsAttention
                || diag.background?.needsBaseUrl
                || diag.woocommerceStep
                || (diag.background?.failing || []).length > 0
                || diag.updatePrompt
                || (diag.payoutReminders || []).length > 0
                || (diag.recoveryKitReminders || []).length > 0
                || (diag.checkoutFailures || []).length > 0
                || (diag.undeliveredWebhooks || []).length > 0
                || (diag.insecureMints || []).length > 0
                || (diag.abandonedKeysets || []).length > 0
                || (diag.skippedMints || []).length > 0
                || (diag.pendingTransfers || []).length > 0);
            if (!hasItems) {
                card.style.display = 'none';
                return;
            }

            const items = [];
            const actions = [];
            const bg = diag.background || {};

            for (const f of (diag.checkoutFailures || [])) {
                const when = (t) => new Date(t * 1000).toLocaleString();
                const why = {
                    mint: `your payment service (${f.mint}) did not answer`,
                    prices: 'the Bitcoin price could not be confirmed by two price sources',
                    setting_up: 'payments were still being set up with your payment service',
                    demo: `your payment service (${f.mint}) now says it is a test service whose money is not real`,
                    keyset_v3: `your payment service (${f.mint}) only offers a newer key type (keysets v3) that CashuPayServer does not support yet`,
                }[f.reason] || `of an error: ${f.detail}`;
                const next = {
                    mint: 'It resumes by itself when the service answers again; if this lasts more than a day, add a backup mint under Store settings.',
                    demo: 'This does not fix itself: choose another mint for this store under Store settings. The money you already hold there stays in your balance and can still be withdrawn.',
                    keyset_v3: KEYSET_V3_NEXT_STEPS,
                }[f.reason] || 'It resumes by itself; this note goes away with the next successful payment.';
                items.push(`Customers of "${f.store}" could not pay with Bitcoin ${f.count === 1 ? 'once' : f.count + ' times'}`
                    + ` between ${when(f.since)} and ${when(f.last)}, because ${why}. ` + next);
            }

            for (const r of (diag.payoutReminders || [])) {
                items.push(`${r.amount} ${String(r.unit).toUpperCase()} of "${r.store}" is waiting at the payment `
                    + 'service. It is safest in your own Lightning wallet: add your Lightning address and '
                    + 'CashuPayServer sends it there by itself.');
            }
            if ((diag.payoutReminders || []).length > 0) {
                actions.push({ label: 'Set up automatic payouts', run: () => switchView('stores') });
            }
            for (const r of (diag.recoveryKitReminders || [])) {
                items.push(r.reason === 'mints_changed'
                    ? `"${r.store}" now uses a payment service your recovery sheet does not list. Print a new one `
                      + 'and replace the old sheet.'
                    : `Print a recovery sheet for "${r.store}": your recovery words plus the payment services it `
                      + 'uses. If this website is ever lost, it is the only way to get all the money back.');
            }
            if ((diag.recoveryKitReminders || []).length > 0) {
                actions.push({ label: 'Go to the recovery sheet', run: () => switchView('settings') });
            }

            if (diag.updatePrompt) {
                const u = diag.updatePrompt;
                items.push(`A newer version of CashuPayServer (v${u.latest}) is available`
                    + (u.notes ? `: ${u.notes}` : '.') + ' ' + (u.howTo || ''));
                actions.push({
                    label: 'How to upgrade',
                    run: () => window.open(u.url, '_blank', 'noopener'),
                });
            }

            // Name the actual cause before the generic "tasks are stale" line, so an
            // upgraded install does not just look broken. Only urgent when nothing else
            // is running background work: with a cron job the site is healthy and this
            // is merely a setting worth filling in.
            if (diag.woocommerceStep) {
                const w = diag.woocommerceStep;
                items.push(w.text);
                if (w.url && w.label) {
                    actions.push({
                        label: w.label,
                        run: () => w.external
                            ? window.open(w.url, '_blank', 'noopener')
                            : (window.location.href = w.url),
                    });
                }
            }

            if (bg.needsBaseUrl) {
                items.push(bg.stale
                    ? 'This server does not know its own web address, so it cannot run '
                      + 'background work on its own. Payments will not be marked paid, and '
                      + 'automatic withdrawals will not happen, until you set it below or '
                      + 'set up a timed check (Settings → Background checks).'
                    : 'This server does not know its own web address. Everything is running '
                      + '(your scheduled task is working), but setting it makes payment links '
                      + 'and background work more reliable.');
                if (diag.suggestedBaseUrl) {
                    actions.push({
                        label: `Use ${diag.suggestedBaseUrl}`,
                        run: () => saveBaseUrl(diag.suggestedBaseUrl),
                    });
                }
            }

            if (bg.stale) {
                const why = 'Until they run, paid orders are not marked paid, your shop is not told, and automatic payouts wait.';
                const how = isWordPressMode
                    ? 'In WordPress they run when your site has visitors; if your host has switched WordPress\'s scheduled tasks off, Settings → Background checks has a message to send to your host.'
                    : 'They run when your shop or this dashboard is visited; for quiet shops, Settings → Background checks shows how to have a free web-cron service run them every few minutes.';
                items.push((bg.secondsAgo === null
                    ? 'Background checks have never run. '
                    : `Background checks last ran ${Math.round(bg.secondsAgo / 60)} minutes ago. `) + why + ' ' + how);
                actions.push({
                    label: 'Open Background checks',
                    run: () => {
                        switchView('settings');
                        document.getElementById('background-card')?.scrollIntoView({ behavior: 'smooth' });
                    },
                });
            }
            const sentence = text => {
                const t = String(text).trim();
                return t.charAt(0).toUpperCase() + t.slice(1) + (/[.!?]$/.test(t) ? '' : '.');
            };
            (diag.pendingTransfers || []).forEach(t => {
                const amount = `${t.amount} ${(t.unit || 'sat').toUpperCase()}`;
                if (t.type === 'token_export') {
                    // Not a fault: a token sits there until someone cashes it in. Say what
                    // the operator can do rather than telling them to wait indefinitely.
                    items.push(`A token for ${amount} has not been cashed in yet. `
                        + 'Under Transfers you can show it again, check whether it has been '
                        + 'used, or take the money back.');
                } else if (t.type === 'donation') {
                    // The detail is the server's own full sentence (it may say the donation
                    // can never arrive), so it replaces the generic advice.
                    items.push(`A donation of ${amount} has not gone through. `
                        + (t.detail ? sentence(t.detail)
                            : 'It keeps retrying; you can also take the money back under Transfers.'));
                } else {
                    items.push(`A withdrawal of ${amount} has not finished yet. `
                        + (t.detail ? sentence(t.detail) + ' ' : '')
                        + 'Do not send it again; it will resolve on its own.');
                }
            });
            (diag.pendingWalletOperations || []).forEach(op => {
                const age = op.ageSeconds >= 86400
                    ? `${Math.round(op.ageSeconds / 86400)} day(s)`
                    : `${Math.round(op.ageSeconds / 60)} minute(s)`;
                const kind = { mint: 'An incoming payment', melt: 'A withdrawal', swap: 'A token exchange' }[op.type]
                    || 'An operation';
                items.push(`${kind} has been unfinished for ${age}. `
                    + 'CashuPayServer keeps checking with the mint and will finish or retire it '
                    + 'automatically — no action needed unless this persists for weeks.');
            });
            (diag.unreachableAccounts || []).forEach(a => {
                const host = (() => { try { return new URL(a.mint).host; } catch (e) { return a.mint; } })();
                // Only operations left unfinished at this mint bring us here.
                const busy = /rate limit|too many requests|\b429\b/i.test(a.error || '');
                const problem = busy
                    ? `is asking us to slow down (too many requests)`
                    : `could not be reached on the last check`;
                items.push(a.primary
                    ? `Your mint (${host}) ${problem}. `
                      + 'While this lasts, payments cannot be completed and money cannot be '
                      + 'withdrawn. Nothing is lost — it resumes on its own.'
                    : `A backup mint (${host}) ${problem}, so an unfinished operation there `
                      + 'waits. It is retried automatically; nothing is lost.');
            });

            (diag.insecureMints || []).forEach(m => {
                items.push(`${m.primary ? 'The mint' : 'The backup mint'} of "${m.store}" is saved as ${m.mint}, `
                    + 'an address without https://, so payments through it would travel unprotected. '
                    + 'CashuPayServer no longer uses it this way. Under Store settings, '
                    + (m.primary ? 'change it to' : 'remove this backup mint and add it again with')
                    + ' the https:// address of the same mint (usually just replace http:// with https://).');
            });
            if ((diag.insecureMints || []).length > 0) {
                actions.push({ label: 'Go to Store settings', run: () => switchView('stores') });
            }

            (diag.recoveringAccounts || []).forEach(a => {
                const host = (() => { try { return new URL(a.mint).host; } catch (e) { return a.mint; } })();
                const what = a.primary
                    ? `Preparing payments with your mint (${host}): checking it for earlier payments to this `
                      + 'store\'s recovery phrase, so nothing is missed or reused. New payments start once '
                      + 'that finishes, usually within minutes. Payments already made are not affected.'
                    : `Preparing the backup mint (${host}); it is used once the same check finishes.`;
                items.push(a.error
                    ? what + ` The last attempt failed (${a.error}); it is retried automatically.`
                    : what);
            });
            (bg.failing || []).forEach(t => {
                let text = `${t.name} keeps failing`
                    + (t.failures > 1 ? ` (${t.failures} times in a row)` : '')
                    + (t.impact ? `: ${t.impact}` : '.');
                if (t.retryAt) {
                    text += ` It is tried again automatically at ${new Date(t.retryAt * 1000).toLocaleTimeString()}.`;
                }
                if (t.message) {
                    text += ` Technical detail: ${t.message}`;
                }
                items.push(text);
            });
            // The itemised list below replaces this count when it is available.
            if (diag.failedWebhookDeliveries > 0 && !(diag.undeliveredWebhooks || []).length) {
                items.push(`${diag.failedWebhookDeliveries} webhook ${diag.failedWebhookDeliveries === 1 ? 'delivery has' : 'deliveries have'} not been acknowledged by the shop.`);
            }
            (diag.stuckInvoices || []).forEach(inv => {
                if (inv.last_poll_error) {
                    items.push(`Payment ${inv.id} could not be checked with the mint: `
                        + `${inv.last_poll_error}`);
                } else {
                    items.push(`Payment ${inv.id} has been mid-processing for over an hour`
                        + (inv.last_poll_state ? ` (the mint last reported it "${inv.last_poll_state}")` : '')
                        + '.');
                }
            });

            body.innerHTML = '';
            const list = document.createElement('ul');
            list.style.cssText = 'margin: 0 0 0 1.1rem; line-height: 1.7; overflow-wrap: anywhere;';
            items.forEach(text => {
                const li = document.createElement('li');
                li.textContent = text; // text node: these strings include server data
                list.appendChild(li);
            });
            const title = document.getElementById('diagnostics-title');
            if (title) {
                title.textContent = diag.needsAttention ? 'Needs attention' : 'Worth knowing';
            }

            body.appendChild(list);

            // A mint is skipped for new payments (test mint, keysets v3 only), even if
            // another mint took the payment: say which and where payments go, with "Got it".
            (diag.skippedMints || []).forEach(s => {
                const host = (u) => { try { return new URL(u).host; } catch (e) { return u; } };
                const why = s.reason === 'demo'
                    ? 'it says it is a test service whose money is not real'
                    : 'it only offers a newer key type (keysets v3) that CashuPayServer does not support yet';
                const where = s.via
                    ? `payments are going to your backup mint ${host(s.via)} instead.`
                    : 'no other mint could take the payment, so customers cannot pay with Bitcoin.';
                const p = document.createElement('p');
                p.style.cssText = 'margin: 0.75rem 0 0;';
                p.appendChild(document.createTextNode(`"${s.store}": your ${s.primary ? 'main' : 'backup'} mint `
                    + `${host(s.mint)} is being skipped because ${why}; ${where} `
                    + (s.reason === 'keyset_v3'
                        ? KEYSET_V3_NEXT_STEPS
                        : 'Choose another mint under Store settings. The money you already hold there stays in your balance and can still be withdrawn.')
                    + ' '));
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-secondary btn-sm';
                btn.textContent = 'Got it';
                btn.addEventListener('click', () => dismissSkippedMints(s.storeId, btn));
                p.appendChild(btn);
                body.appendChild(p);
            });

            // A mint dropped old records during recovery: say so once, with "Got it".
            (diag.abandonedKeysets || []).forEach(a => {
                const host = (() => { try { return new URL(a.mint).host; } catch (e) { return a.mint; } })();
                const p = document.createElement('p');
                p.style.cssText = 'margin: 0.75rem 0 0;';
                p.appendChild(document.createTextNode(`"${a.store}" (mint ${host}): Your mint has removed an old `
                    + 'part of its records. Anything that was left there could not be checked and may be lost. '
                    + 'Nothing else needs doing. '));
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-secondary btn-sm';
                btn.textContent = 'Got it';
                btn.addEventListener('click', () => dismissAbandonedKeysets(a.storeId, btn));
                p.appendChild(btn);
                body.appendChild(p);
            });

            // Shop notifications the shop never confirmed, each with "Tell the shop again".
            const undelivered = diag.undeliveredWebhooks || [];
            if (undelivered.length > 0) {
                const heading = document.createElement('p');
                heading.style.cssText = 'margin: 0.75rem 0 0.25rem; font-weight: 600;';
                heading.textContent = 'Your shop has not confirmed these updates about its orders:';
                body.appendChild(heading);
                const eventNames = {
                    InvoiceSettled: 'paid', InvoicePaymentSettled: 'paid', InvoiceProcessing: 'payment arriving',
                    InvoiceReceivedPayment: 'payment arriving', InvoiceExpired: 'expired', InvoiceInvalid: 'cancelled',
                    InvoiceCreated: 'created',
                };
                const when = t => new Date(t * 1000).toLocaleString();
                const dlist = document.createElement('ul');
                dlist.style.cssText = 'margin: 0 0 0 1.1rem; line-height: 1.7; overflow-wrap: anywhere;';
                undelivered.forEach(d => {
                    const li = document.createElement('li');
                    const what = d.orderId ? `Order ${d.orderId}` : `Payment ${d.invoiceId || d.deliveryId}`;
                    const last = d.statusCode
                        ? `the shop answered with error ${d.statusCode}`
                        : 'the shop could not be reached';
                    let text = `${what}: "${eventNames[d.event] || d.event}" notice, tried ${d.attempts} `
                        + `time${d.attempts === 1 ? '' : 's'}, ${last}. `;
                    text += d.gaveUp
                        ? 'Automatic retries have stopped.'
                        : (d.nextAttemptAt ? `Next automatic try: ${when(d.nextAttemptAt)}.` : '');
                    if (d.webhookDeleted) {
                        text += ' The shop connection it belonged to was removed, so it cannot be sent again.';
                    }
                    li.appendChild(document.createTextNode(text + ' '));
                    if (!d.webhookDeleted) {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'btn btn-secondary btn-sm';
                        btn.textContent = 'Tell the shop again';
                        btn.addEventListener('click', () => redeliverWebhook(d.deliveryId, btn));
                        li.appendChild(btn);
                    }
                    dlist.appendChild(li);
                });
                body.appendChild(dlist);
            }

            actions.forEach(action => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-secondary btn-sm';
                button.style.margin = '0.75rem 0.5rem 0 0';
                button.textContent = action.label;
                button.addEventListener('click', action.run);
                body.appendChild(button);
            });

            card.style.display = '';
        }

        // What actually works for money held at a mint that moved to keysets v3 only:
        // Lightning withdrawal and exchanging ecash at that mint do not.
        const KEYSET_V3_NEXT_STEPS = 'This does not fix itself. Money you already hold at that mint cannot be '
            + 'withdrawn over Lightning while it offers only keysets v3, but it is safe in this wallet. To take it '
            + 'out now, switch this store to another mint under Store settings (confirm when it warns about the '
            + 'balance, and do not keep the old mint as a backup), then use "Recover Funds From a Previous Mint" '
            + 'on the Stores page to export it as a Cashu token '
            + 'for a wallet app that supports keysets v3. Otherwise it stays here until a CashuPayServer update '
            + 'supports keysets v3.';

        async function dismissSkippedMints(storeId, btn) {
            btn.disabled = true;
            try {
                const response = await postWithCsrf(adminUrl, new URLSearchParams({
                    action: 'dismiss_skipped_mints', store_id: storeId,
                }));
                if (!response.ok) {
                    const result = await response.json().catch(() => ({}));
                    showToast(result.error || 'Could not dismiss it', 'error');
                }
            } catch (e) {
                showToast('Could not dismiss it', 'error');
            }
            btn.disabled = false;
            loadDashboard();
        }

        async function dismissAbandonedKeysets(storeId, btn) {
            btn.disabled = true;
            try {
                const response = await postWithCsrf(adminUrl, new URLSearchParams({
                    action: 'dismiss_abandoned_keysets', store_id: storeId,
                }));
                if (!response.ok) {
                    const result = await response.json().catch(() => ({}));
                    showToast(result.error || 'Could not dismiss it', 'error');
                }
            } catch (e) {
                showToast('Could not dismiss it', 'error');
            }
            btn.disabled = false;
            loadDashboard();
        }

        async function redeliverWebhook(deliveryId, btn) {
            btn.disabled = true;
            try {
                const response = await postWithCsrf(adminUrl, new URLSearchParams({
                    action: 'redeliver_webhook', delivery_id: deliveryId,
                }));
                const result = await response.json().catch(() => ({}));
                if (!response.ok) {
                    showToast(result.error || 'Could not send it again', 'error');
                } else {
                    showToast(result.delivered ? 'The shop has been told' : 'Sending again; it keeps retrying by itself', 'success');
                }
            } catch (e) {
                showToast('Could not send it again', 'error');
            }
            btn.disabled = false;
            loadDashboard();
        }

        function renderProxySeen(seen) {
            const box = document.getElementById('proxy-seen');
            if (!box || !seen) return;
            let text = `Your address, as this server sees it: ${seen.seenAs}.`;
            if (seen.peerIsCloudflare || seen.cloudflareHeader) {
                text += ' Your site is behind Cloudflare.';
                if (seen.mode === 'direct') {
                    text += ' With "Visitors connect directly", every visitor counts as Cloudflare\'s address: choose Automatic.';
                }
            } else if (seen.proxied && seen.seenAs === seen.peer) {
                text += ` The request came through a proxy (${seen.peer}) whose information is not used. `
                    + 'If the address above is not yours, choose Automatic.';
            }
            box.textContent = text;
        }

        async function loadDataFolder() {
            try {
                const response = await fetch(`${adminUrl}?api=data_folder`);
                if (!response.ok) return;
                const data = await response.json();
                document.getElementById('data-folder-path').textContent = data.path || '';
                // Inside the website (or found downloadable): offer the move (UX-A10).
                const box = document.getElementById('data-folder-move');
                if (box && (data.insideWebsite || data.exposed)) {
                    const text = document.getElementById('data-folder-move-text');
                    const btn = document.getElementById('data-folder-move-btn');
                    if (data.canMove) {
                        text.textContent = 'This folder is inside your website. If the web server ever hands it out, '
                            + 'anyone could take the money in it. It can be moved to ' + data.target
                            + ', outside the website. Payments pause for a few seconds while it moves.';
                        btn.style.display = '';
                    } else {
                        text.textContent = 'This folder is inside your website. ' + (data.reason || '');
                        btn.style.display = 'none';
                        showDataFolderHelp(document.getElementById('data-folder-move-result'), '', data.hostHelp);
                    }
                    box.style.display = '';
                }
            } catch (e) {
                // The path simply stays unknown.
            }
        }

        /** A message, plus text to send to the hosting provider when they can fix it. */
        function showDataFolderHelp(target, message, hostHelp) {
            if (!target) return;
            target.textContent = '';
            if (message) {
                const p = document.createElement('p');
                p.className = 'form-help';
                p.style.color = 'var(--danger)';
                p.textContent = message;
                target.appendChild(p);
            }
            if (hostHelp) {
                const p = document.createElement('p');
                p.className = 'form-help';
                p.textContent = 'Send this to your hosting provider:';
                const area = document.createElement('textarea');
                area.readOnly = true;
                area.rows = 5;
                area.style.width = '100%';
                area.value = hostHelp;
                target.appendChild(p);
                target.appendChild(area);
            }
        }

        /** Move the data folder out of the website (UX-A10), password-confirmed. */
        async function moveDataFolder(resultEl, button) {
            const password = prompt(isWordPressMode
                ? 'Enter your WordPress password to move the data folder:'
                : 'Re-enter your admin password to move the data folder:');
            if (!password) return;
            if (button) button.disabled = true;
            showDataFolderHelp(resultEl, '', null);
            showToast('Moving your data. This can take a minute.');
            try {
                const response = await postWithCsrf(adminUrl, 'action=move_data_folder&password=' + encodeURIComponent(password));
                const result = await response.json().catch(() => ({}));
                if (response.ok && result.success) {
                    alert('Done. Your data is now in ' + result.path + ', outside the website.');
                    location.reload();
                    return;
                }
                showDataFolderHelp(resultEl, result.error || 'Moving the data folder did not work.', result.hostHelp);
            } catch (e) {
                showDataFolderHelp(resultEl, 'Moving the data folder did not work. Check your connection and try again.', null);
            } finally {
                if (button) button.disabled = false;
            }
        }

        async function loadAlertSettings() {
            try {
                const response = await fetch(`${adminUrl}?api=alert_settings`);
                if (!response.ok) return;
                const data = await response.json();
                document.getElementById('alert-email').value = data.email || '';
                document.getElementById('alert-npub').value = data.npub || '';
                document.getElementById('alert-sender-npub').textContent = data.senderNpub || '';
            } catch (e) {
                // The fields stay empty; saving still works.
            }
        }

        async function loadProxySettings() {
            try {
                const response = await fetch(`${adminUrl}?api=proxy_settings`);
                if (!response.ok) return;
                const data = await response.json();
                document.querySelectorAll('input[name="proxy-mode"]').forEach(r => { r.checked = r.value === data.mode; });
                document.getElementById('proxy-list').value = (data.trustedProxies || []).join('\n');
                document.getElementById('proxy-cloudflare').checked = !!data.behindCloudflare;
                document.getElementById('proxy-custom').style.display = data.mode === 'custom' ? '' : 'none';
                renderProxySeen(data.seen);
            } catch (e) {
                // The card simply stays empty.
            }
        }

        async function saveProxySettings() {
            const mode = document.querySelector('input[name="proxy-mode"]:checked')?.value || 'auto';
            const response = await postWithCsrf(adminUrl,
                `action=save_proxy_settings&mode=${encodeURIComponent(mode)}`
                + `&trusted_proxies=${encodeURIComponent(document.getElementById('proxy-list').value)}`
                + `&behind_cloudflare=${document.getElementById('proxy-cloudflare').checked ? '1' : '0'}`);
            const result = await response.json().catch(() => ({}));
            if (!response.ok) {
                showToast(result.error || 'Could not save', 'error');
                return;
            }
            renderProxySeen(result.seen);
            showToast('Saved', 'success');
        }

        async function changePassword() {
            const current = document.getElementById('current-password').value;
            const next = document.getElementById('new-password').value;
            if (next !== document.getElementById('confirm-password').value) {
                showToast('The new passwords do not match', 'error');
                return;
            }
            const response = await postWithCsrf(adminUrl,
                `action=change_password&current_password=${encodeURIComponent(current)}`
                + `&new_password=${encodeURIComponent(next)}`);
            const result = await response.json().catch(() => ({}));
            if (!response.ok) {
                showToast(result.error || 'Could not change the password', 'error');
                return;
            }
            // The server replaces the CSRF token when the password changes.
            if (result.csrfToken) {
                const metaTag = document.querySelector('meta[name="csrf-token"]');
                if (metaTag) metaTag.content = result.csrfToken;
            }
            ['current-password', 'new-password', 'confirm-password'].forEach(id => {
                document.getElementById(id).value = '';
            });
            closeModal('modal-change-password');
            showToast('Password changed. Other devices have been logged out.', 'success');
        }

        async function logoutEverywhere() {
            if (!confirm('Log out on every device, including this one?')) return;
            await postWithCsrf(adminUrl, 'action=logout_everywhere');
            window.location.reload();
        }

        /** Pin the canonical origin so credential-bearing self-requests have a target. */
        async function saveBaseUrl(url, confirmOtherHost = false) {
            const response = await postWithCsrf(
                adminUrl,
                `action=save_base_url&base_url=${encodeURIComponent(url)}`
                    + (confirmOtherHost ? '&confirm_other_host=1' : '')
            );
            const result = await response.json().catch(() => ({}));
            if (response.status === 409 && result.confirmOtherHost) {
                if (confirm(result.error + '\n\nUse it anyway? Only do this if you are sure this is your server.')) {
                    return saveBaseUrl(url, true);
                }
                return;
            }
            if (!response.ok) {
                showToast(result.error || 'Could not save the server URL', 'error');
                return;
            }
            showToast('Server URL saved. Background tasks will resume.', 'success');
            loadDashboard();
        }

        function renderTransfers(containerId, transfers) {
            const container = document.getElementById(containerId);
            if (!container) return;

            if (!transfers || transfers.length === 0) {
                container.innerHTML = `
                    <div class="empty-state">
                        <div class="empty-state-icon">↗</div>
                        <p>No transfers out yet</p>
                    </div>
                `;
                return;
            }

            const meta = {
                lightning:         { icon: '⚡', label: 'Lightning withdrawal' },
                lightning_address: { icon: '⚡', label: 'Lightning withdrawal' },
                auto_withdraw:     { icon: '🔄', label: 'Auto-withdrawal' },
                token_export:      { icon: '🎟️', label: 'Token export' },
                donation:          { icon: '❤️', label: 'Donation' },
            };

            container.innerHTML = transfers.map(t => {
                const m = meta[t.type] || { icon: '↗', label: t.type };
                const date = new Date(t.createdTime * 1000).toLocaleDateString();
                const unit = (t.unit || 'sat').toUpperCase();
                const dest = t.destination
                    ? (t.destination.length > 32 ? escapeHtml(t.destination.slice(0, 30)) + '…' : escapeHtml(t.destination))
                    : '';
                const feeText = (t.fee && t.fee > 0) ? ` · fee ${formatAmount(t.fee, t.unit)}` : '';
                const statusClass = t.status === 'completed' ? 'settled' : (t.status === 'failed' ? 'expired' : 'new');

                // A token that is still out there is money the operator can act on: show
                // it again (a lost QR code must not mean lost funds), ask the mint whether
                // it has been cashed in, or take it back.
                const isToken = t.type === 'token_export' || t.type === 'donation';
                const actionable = isToken && t.status === 'pending' && t.hasToken;
                const label = t.status === 'pending'
                    ? (isToken ? 'waiting to be cashed in' : 'in progress')
                    : t.status;

                const actions = actionable ? `
                        <div class="transfer-actions" style="display: flex; gap: 0.4rem; flex-wrap: wrap; margin-top: 0.5rem;">
                            <button class="btn btn-secondary" style="padding: 0.25rem 0.6rem; font-size: 0.75rem;"
                                    data-transfer="${escapeHtml(t.id)}" data-act="show">Show token</button>
                            <button class="btn btn-secondary" style="padding: 0.25rem 0.6rem; font-size: 0.75rem;"
                                    data-transfer="${escapeHtml(t.id)}" data-act="check">Check if cashed in</button>
                            <button class="btn btn-secondary" style="padding: 0.25rem 0.6rem; font-size: 0.75rem;"
                                    data-transfer="${escapeHtml(t.id)}" data-act="reclaim">Take the money back</button>
                        </div>` : '';

                return `
                    <div class="list-item" style="${actionable ? 'flex-wrap: wrap;' : ''}">
                        <div class="list-icon ${statusClass}">${m.icon}</div>
                        <div class="list-content">
                            <div class="list-title">${m.label}</div>
                            <div class="list-subtitle">${date}${dest ? ' · ' + dest : ''}${feeText}</div>
                        </div>
                        <div class="list-amount">
                            <div class="list-amount-value">-${formatAmount(t.amount, t.unit)} ${escapeHtml(unit)}</div>
                            <div class="list-amount-status ${statusClass}">${escapeHtml(label)}</div>
                        </div>
                        ${actions ? `<div style="flex-basis: 100%;">${actions}</div>` : ''}
                    </div>
                `;
            }).join('');

            container.querySelectorAll('[data-transfer]').forEach(btn => {
                btn.addEventListener('click', () => handleTransferAction(btn.dataset.transfer, btn.dataset.act, btn));
            });
        }

        /** Show token / check if cashed in / take the money back. */
        async function handleTransferAction(id, act, btn) {
            const original = btn.textContent;
            btn.disabled = true;
            btn.textContent = '…';

            try {
                if (act === 'show') {
                    const res = await postWithCsrf(adminUrl, `action=transfer_token&id=${encodeURIComponent(id)}`);
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) { showToast(data.error || 'Could not load the token', 'error'); return; }
                    showTokenModal(data.token, data.amount, data.unit);
                    return;
                }

                if (act === 'check') {
                    const res = await postWithCsrf(adminUrl, `action=check_transfer&id=${encodeURIComponent(id)}`);
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) { showToast(data.error || 'Could not check', 'error'); return; }
                    alert(data.message);
                    loadDashboard();
                    return;
                }

                if (act === 'reclaim') {
                    if (!confirm('Take this money back?\n\n'
                        + 'The token will stop working, so make sure nobody is about to use it. '
                        + 'The ecash returns to your balance (minus any mint fee).')) {
                        return;
                    }
                    const res = await postWithCsrf(adminUrl, `action=reclaim_transfer&id=${encodeURIComponent(id)}`);
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) { alert(data.error || 'Could not take the money back'); return; }
                    showToast(data.message, 'success');
                    loadDashboard();
                }
            } catch (e) {
                showToast(e.message || 'Something went wrong', 'error');
            } finally {
                btn.disabled = false;
                btn.textContent = original;
            }
        }

        function copyTokenView() {
            const text = document.getElementById('token-view-text').value
                || document.getElementById('token-view-text').textContent;
            navigator.clipboard?.writeText(text)
                .then(() => showToast('Token copied', 'success'))
                .catch(() => {
                    // Clipboard access needs a secure context and permission; selecting
                    // the text is the fallback that always works.
                    document.getElementById('token-view-text').select();
                    showToast('Press Ctrl/Cmd+C to copy', '');
                });
        }

        /** Re-display a token with its QR, the same way the export screen does. */
        function showTokenModal(token, amount, unit) {
            const modal = document.getElementById('modal-token-view');
            document.getElementById('token-view-amount').textContent =
                `${formatAmount(amount, unit)} ${(unit || 'sat').toUpperCase()}`;
            document.getElementById('token-view-text').value = token;

            const qr = document.getElementById('token-view-qr');
            qr.innerHTML = '';
            try {
                if (typeof AnimatedQR !== 'undefined' && AnimatedQR.needsAnimation(token)) {
                    if (activeAnimatedQr) activeAnimatedQr.destroy();
                    activeAnimatedQr = new AnimatedQR(qr, { frameRate: 200, maxFragmentLen: 200, qrSize: 260, errorCorrection: 'M' });
                    activeAnimatedQr.encode(token);
                } else if (typeof QRious !== 'undefined') {
                    const canvas = document.createElement('canvas');
                    qr.appendChild(canvas);
                    new QRious({ element: canvas, value: token, size: Math.min(260, window.innerWidth - 80),
                        backgroundAlpha: 1, foreground: '#000000', background: '#ffffff', level: 'L' });
                }
            } catch (e) {
                console.error('QR render failed', e);
                const warning = document.createElement('div');
                warning.style.cssText = 'color: #888; text-align: center; padding: 2rem; font-size: 0.9rem;';
                warning.textContent = 'The QR code could not be shown. Copy the token below instead.';
                qr.innerHTML = '';
                qr.appendChild(warning);
            }

            modal.classList.add('visible');
        }

        function renderStores(stores) {
            // Legacy function - no longer used for store list view
            // Kept for compatibility if needed elsewhere
            const container = document.getElementById('stores-list');
            if (!container) return;

            container.innerHTML = stores.map(store => `
                <div class="list-item" data-store-id="${escapeHtml(store.id)}" data-store-name="${escapeHtml(store.name)}" onclick="showStoreDetails(this.dataset.storeId, this.dataset.storeName)">
                    <div class="list-icon" style="background: rgba(247, 147, 26, 0.2);">🏪</div>
                    <div class="list-content">
                        <div class="list-title">${escapeHtml(store.name)}</div>
                        <div class="list-subtitle">${escapeHtml(store.id)}</div>
                    </div>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polyline points="9 18 15 12 9 6"></polyline>
                    </svg>
                </div>
            `).join('');
        }

        // Actions
        async function handleWithdraw() {
            const address = document.getElementById('withdraw-address').value;
            const mintUnit = dashboardData?.mintUnit || 'sat';
            const isFiatMint = isFiatUnit(mintUnit);
            const isBolt11 = /^ln(bc|tb|tbs|bcrt)[0-9]/i.test(address);
            const isLnAddress = !isBolt11 && address.includes('@');
            const isLightningDestination = isBolt11 || isLnAddress;

            // For ALL Lightning destinations with fiat mints, amount is in SATS
            // For sat mints or non-Lightning destinations, amount is in mint units
            let amount;
            let amountIsSats = '0';

            if (isLightningDestination && (isFiatMint || mintUnit === 'msat')) {
                // Amount is in sats (integer) for all Lightning destinations. An msat
                // mint is no exception: the field is labelled SAT, and sending its value
                // as msat paid a Lightning invoice 1000 times too large.
                amount = parseInt(document.getElementById('withdraw-amount').value, 10) || 0;
                amountIsSats = '1';
            } else {
                // Amount is in mint units (parse normally)
                amount = parseAmount(document.getElementById('withdraw-amount').value, mintUnit);
            }

            const donate = document.getElementById('withdraw-donate').checked ? '1' : '0';

            if (!address || !amount) {
                showToast('Please fill all fields', 'error');
                return;
            }

            if (!currentStoreId) {
                showToast('No store selected', 'error');
                return;
            }

            const withdrawBtn = document.getElementById('btn-confirm-withdraw');
            const withdrawBtnOrigText = withdrawBtn.textContent;
            withdrawBtn.textContent = 'Processing, please wait...';
            withdrawBtn.disabled = true;

            try {
                const response = await postWithCsrf(adminUrl,
                    `action=manual_melt&store_id=${encodeURIComponent(currentStoreId)}&address=${encodeURIComponent(address)}&amount=${amount}&donate=${donate}&amount_is_sats=${amountIsSats}`
                );

                const result = await response.json();
                const unitLabel = mintUnit.toUpperCase();

                if (response.ok) {
                    // For all Lightning destinations with fiat mint, show amount in sats
                    let msg;
                    if (isLightningDestination && isFiatMint) {
                        msg = `Sent ${amount} SAT!`;
                    } else {
                        msg = `Sent ${formatAmount(result.amountPaid, mintUnit)} ${unitLabel}!`;
                    }
                    if (result.changePending) {
                        msg += ' The leftover is still coming back from the mint and will show in your balance shortly.';
                    }

                    if (result.donationSuccess && result.donated > 0) {
                        showToast(msg, 'success');
                        setTimeout(() => {
                            showToast(`Thank you for your ${formatAmount(result.donated, mintUnit)} ${unitLabel} donation!`, 'success');
                        }, 1500);
                    } else {
                        showToast(msg, 'success');
                    }
                    closeModal('modal-withdraw');
                    loadDashboard();
                } else {
                    showToast(result.error || 'Withdrawal failed', 'error');
                    withdrawBtn.textContent = withdrawBtnOrigText;
                    withdrawBtn.disabled = false;
                }
            } catch (e) {
                showToast('Withdrawal failed', 'error');
                withdrawBtn.textContent = withdrawBtnOrigText;
                withdrawBtn.disabled = false;
            }
        }

        // Donation percentage constant
        const DONATION_PERCENT = <?php echo CASHUPAY_DONATION_PERCENT; ?>;

        // API base URL for Greenfield API calls
        let API_BASE_URL = <?php echo json_encode(Urls::api()); ?>;

        // Lightning routing fee buffer (same as auto-melt uses)
        const LN_FEE_BUFFER_PERCENT = 2; // 2%
        const LN_FEE_BUFFER_MIN = 10;    // minimum 10 sats

        // Track if bolt-11 has fixed amount
        let bolt11FixedAmount = null;
        let bolt11FeeEstimate = null;
        let bolt11MeltError = false;
        let bolt11FetchTimeout = null;

        // Handle destination input (detect bolt-11 and auto-fill amount)
        function handleDestinationInput() {
            const input = document.getElementById('withdraw-address').value.trim();
            const helpText = document.getElementById('withdraw-destination-help');
            const amountInput = document.getElementById('withdraw-amount');

            // Clear any pending timeout
            if (bolt11FetchTimeout) {
                clearTimeout(bolt11FetchTimeout);
                bolt11FetchTimeout = null;
            }

            // Check if it looks like a bolt-11 invoice
            const isBolt11 = /^ln(bc|tb|tbs|bcrt)[0-9]/i.test(input);
            const isLightningAddress = !isBolt11 && input.includes('@');

            if (isBolt11 && input.length > 20) {
                helpText.textContent = 'Checking invoice amount...';
                helpText.style.color = 'var(--accent)';

                // Debounce the fetch
                bolt11FetchTimeout = setTimeout(async () => {
                    try {
                        const response = await postWithCsrf(adminUrl,
                            `action=get_bolt11_amount&bolt11=${encodeURIComponent(input)}&store_id=${encodeURIComponent(currentStoreId || '')}`
                        );
                        const result = await response.json();

                        if (result.meltError) {
                            // Mint rejected the invoice - withdrawal won't work
                            bolt11FixedAmount = null;
                            bolt11FeeEstimate = null;
                            bolt11MeltError = true;
                            amountInput.disabled = true;
                            document.getElementById('btn-withdraw-max').disabled = true;
                            const amountInfo = result.amountSats > 0 ? ` (${result.amountSats.toLocaleString()} SAT)` : '';
                            helpText.textContent = `Mint error${amountInfo}: ${result.meltError}`;
                            helpText.style.color = 'var(--error)';
                            updateWithdrawInfo();
                        } else if (result.hasAmount && result.amountSats > 0) {
                            // Invoice has encoded amount - auto-fill and disable amount editing
                            bolt11FixedAmount = result.amountSats;
                            bolt11FeeEstimate = result.feeEstimate;
                            bolt11MeltError = false;
                            amountInput.value = result.amountSats;
                            amountInput.disabled = true;
                            document.getElementById('btn-withdraw-max').disabled = true;
                            helpText.textContent = `Invoice amount: ${result.amountSats.toLocaleString()} SAT (fixed)`;
                            helpText.style.color = 'var(--success)';
                            updateWithdrawInfo();
                        } else if (result.error) {
                            throw new Error(result.error);
                        } else {
                            // Amountless invoice: the withdrawal refuses these, so say so now
                            // instead of inviting an amount that fails on submit.
                            bolt11FixedAmount = null;
                            bolt11FeeEstimate = null;
                            bolt11MeltError = true;
                            amountInput.disabled = true;
                            document.getElementById('btn-withdraw-max').disabled = true;
                            helpText.textContent = 'This invoice has no amount set. Please create an invoice for a specific amount, or use a Lightning address.';
                            helpText.style.color = 'var(--error)';
                            updateWithdrawInfo();
                        }
                    } catch (e) {
                        console.error('Failed to check bolt-11:', e);
                        bolt11FixedAmount = null;
                        bolt11FeeEstimate = null;
                        bolt11MeltError = false;
                        amountInput.disabled = false;
                        document.getElementById('btn-withdraw-max').disabled = false;
                        helpText.textContent = 'Could not verify invoice';
                        helpText.style.color = 'var(--error)';
                    }
                }, 300);
            } else if (isLightningAddress) {
                // Lightning address detected
                bolt11FixedAmount = null;
                bolt11FeeEstimate = null;
                bolt11MeltError = false;
                amountInput.disabled = false;
                document.getElementById('btn-withdraw-max').disabled = false;
                helpText.textContent = 'Lightning address detected';
                helpText.style.color = 'var(--accent)';
            } else {
                // Incomplete input or unknown format
                bolt11FixedAmount = null;
                bolt11FeeEstimate = null;
                bolt11MeltError = false;
                amountInput.disabled = false;
                document.getElementById('btn-withdraw-max').disabled = false;
                helpText.textContent = 'Lightning address or BOLT-11 invoice';
                helpText.style.color = 'var(--text-secondary)';
            }

            updateWithdrawInfo();
        }

        // Track last estimate for display
        let lastWithdrawEstimate = null;
        let withdrawEstimateTimeout = null;

        // Update withdraw info (donation amount and total from wallet)
        function updateWithdrawInfo() {
            const mintUnit = dashboardData?.mintUnit || 'sat';
            const donate = document.getElementById('withdraw-donate').checked;
            const balance = dashboardData?.exportAvailable || 0;
            const isFiatMint = isFiatUnit(mintUnit);

            // Lightning withdrawals ALWAYS use SAT (Lightning Network operates in satoshis)
            const amountSats = parseInt(document.getElementById('withdraw-amount').value, 10) || 0;
            const destination = document.getElementById('withdraw-address').value.trim();

            // Update fiat equivalent display for fiat mints
            const equivEl = document.getElementById('withdraw-amount-fiat-equiv');
            if (isFiatMint && amountSats > 0) {
                // If we have an estimate from the mint, use actual cost
                if (lastWithdrawEstimate && lastWithdrawEstimate.amountSats === amountSats) {
                    const cost = lastWithdrawEstimate.costMintUnit;
                    const fee = lastWithdrawEstimate.feeReserve;
                    equivEl.innerHTML = `Cost: ${formatAmount(cost, mintUnit)} + ${formatAmount(fee, mintUnit)} fee = <strong>${formatAmount(cost + fee, mintUnit)} ${escapeHtml(mintUnit.toUpperCase())}</strong>`;
                    equivEl.style.display = 'block';
                } else if (dashboardData?.balanceInSats > 0) {
                    // Fallback to our approximation
                    const rate = dashboardData.balance / dashboardData.balanceInSats;
                    const fiatAmount = amountSats * rate;
                    equivEl.textContent = `≈ ${formatAmount(Math.round(fiatAmount), mintUnit)} ${mintUnit.toUpperCase()} (estimate)`;
                    equivEl.style.display = 'block';
                } else {
                    equivEl.style.display = 'none';
                }
            } else {
                equivEl.style.display = 'none';
            }

            // Update donation amount display
            let donationAmount = 0;
            let donationUnit = 'sat';

            if (donate && amountSats > 0) {
                if (isFiatMint && dashboardData?.balance > 0 && dashboardData?.balanceInSats > 0) {
                    // Fiat mint: estimate donation in mint units using exchange rate
                    const rate = dashboardData.balance / dashboardData.balanceInSats;
                    const amountMintUnit = Math.round(amountSats * rate);
                    donationAmount = Math.max(1, Math.floor(amountMintUnit * DONATION_PERCENT / 100));
                    // Don't donate more than 10%
                    donationAmount = Math.min(donationAmount, Math.floor(amountMintUnit * 0.1));
                    donationUnit = dashboardData.mintUnit || 'sat';
                } else if (!isFiatMint) {
                    // Sat mint: donation is in sats
                    donationAmount = Math.max(1, Math.floor(amountSats * DONATION_PERCENT / 100));
                    // Don't donate more than 10%
                    donationAmount = Math.min(donationAmount, Math.floor(amountSats * 0.1));
                }
            }
            document.getElementById('donate-amount').textContent = formatAmount(donationAmount, donationUnit);

            // Update total from wallet display
            const maxWithDonation = document.getElementById('withdraw-max-with-donation');

            if (amountSats > 0) {
                let notes = [];

                if (isFiatMint) {
                    // Fiat mint: show actual cost if available
                    if (lastWithdrawEstimate && lastWithdrawEstimate.amountSats === amountSats) {
                        const total = lastWithdrawEstimate.totalCost;
                        if (donate) {
                            notes.push(`from ${mintUnit.toUpperCase()} balance + donation`);
                        } else {
                            notes.push(`from ${mintUnit.toUpperCase()} balance`);
                        }
                    } else {
                        notes.push('paid from ' + mintUnit.toUpperCase() + ' balance');
                        notes.push('+ LN fees');
                        if (donate) {
                            notes.push('+ donation');
                        }
                    }
                } else {
                    // Sat mint: donation + LN fees
                    if (donationAmount > 0) {
                        notes.push(`+${formatAmount(donationAmount, 'sat')} donation`);
                    }
                    notes.push('+ LN fees');
                }

                if (notes.length > 0) {
                    maxWithDonation.textContent = ` (${notes.join(', ')})`;
                } else {
                    maxWithDonation.textContent = '';
                }
            } else {
                maxWithDonation.textContent = '';
            }

            // Validate and update button state
            const withdrawBtn = document.getElementById('btn-confirm-withdraw');

            if (bolt11MeltError) {
                // Mint rejected the invoice - disable withdraw
                withdrawBtn.disabled = true;
            } else if (isFiatMint) {
                // For fiat mint, validate against actual cost if we have estimate
                if (lastWithdrawEstimate && lastWithdrawEstimate.amountSats === amountSats) {
                    withdrawBtn.disabled = amountSats < 1 || !lastWithdrawEstimate.canAfford;
                } else {
                    // Just check that amount > 0 (server will validate)
                    withdrawBtn.disabled = amountSats < 1;
                }
            } else if (bolt11FixedAmount && bolt11FeeEstimate !== null) {
                // We have an actual fee from the melt quote - use it instead of generic buffer
                const totalNeeded = amountSats + bolt11FeeEstimate;
                const donationAmount = donate ? Math.max(1, Math.floor(amountSats * DONATION_PERCENT / 100)) : 0;
                withdrawBtn.disabled = amountSats < 1 || (totalNeeded + donationAmount) > balance;
            } else {
                // For sat mint, validate against balance with generic fee buffer
                let maxSats = balance;

                // Reserve buffer for Lightning routing fees
                const feeBuffer = Math.max(LN_FEE_BUFFER_MIN, Math.floor(balance * LN_FEE_BUFFER_PERCENT / 100));
                maxSats = balance - feeBuffer;

                // Account for donation percentage
                if (donate) {
                    maxSats = Math.floor(maxSats / (1 + DONATION_PERCENT / 100));
                }

                const isValid = amountSats > 0 && amountSats <= maxSats;
                withdrawBtn.disabled = !isValid;
            }

            // For fiat mints, debounce fetch actual cost from mint
            if (isFiatMint && amountSats > 0 && destination) {
                const estimateKey = `${destination}|${amountSats}`;
                if (estimateKey !== lastWithdrawEstimateKey) {
                    clearTimeout(withdrawEstimateTimeout);
                    withdrawEstimateTimeout = setTimeout(async () => {
                        lastWithdrawEstimateKey = estimateKey;
                        const estimate = await getWithdrawalEstimate(destination, amountSats);
                        // Discard a result whose inputs have since changed.
                        if (estimate && lastWithdrawEstimateKey === estimateKey) {
                            lastWithdrawEstimate = estimate;
                            updateWithdrawInfo(); // Re-render with actual cost
                        }
                    }, 500);
                }
            }
        }

        // Inputs the last estimate was computed for, so a re-render does not re-request.
        let lastWithdrawEstimateKey = null;

        // Get withdrawal estimate from mint (actual cost at mint's exchange rate)
        async function getWithdrawalEstimate(destination, amountSats) {
            if (!currentStoreId || !destination || amountSats < 1) {
                return null;
            }

            try {
                const response = await postWithCsrf(
                    adminUrl,
                    `action=get_withdrawal_estimate&store_id=${encodeURIComponent(currentStoreId)}`
                    + `&destination=${encodeURIComponent(destination)}&amount_sats=${amountSats}`
                );
                const data = await response.json();
                return data.success ? data : null;
            } catch (e) {
                console.error('Failed to get withdrawal estimate:', e);
                return null;
            }
        }

        // Withdraw max amount (always in SAT for Lightning withdrawals)
        async function withdrawMax() {
            const mintUnit = dashboardData?.mintUnit || 'sat';
            const donate = document.getElementById('withdraw-donate').checked;
            const isFiatMint = isFiatUnit(mintUnit);
            const destination = document.getElementById('withdraw-address').value.trim();

            // Get balance in SAT
            let maxSats;
            if (isFiatMint) {
                // Scaled to the part one withdrawal can use (one mint's worth).
                const total = dashboardData?.balance || 0;
                maxSats = total > 0
                    ? Math.floor((dashboardData?.balanceInSats || 0) * (dashboardData?.exportAvailable || 0) / total)
                    : 0;
                if (!maxSats || maxSats <= 0) {
                    showToast('Could not calculate max amount (no exchange rate)', 'error');
                    return;
                }

                // For fiat mints with a destination, query mint for actual max
                if (destination) {
                    const estimate = await getWithdrawalEstimate(destination, maxSats);
                    if (estimate && estimate.maxAffordableSats > 0) {
                        maxSats = estimate.maxAffordableSats;
                        // Apply fee buffer to mint's calculated max
                        const feeBuffer = Math.max(LN_FEE_BUFFER_MIN, Math.floor(maxSats * LN_FEE_BUFFER_PERCENT / 100));
                        maxSats = maxSats - feeBuffer;
                        document.getElementById('withdraw-amount').value = Math.max(0, maxSats);
                        updateWithdrawInfo();
                        return;
                    }
                }
            } else {
                // One withdrawal is paid from one mint; an msat balance is 1000 per sat.
                const spendable = dashboardData?.exportAvailable || 0;
                maxSats = mintUnit === 'msat' ? Math.floor(spendable / 1000) : spendable;
            }

            // Reserve buffer for Lightning routing fees
            const feeBuffer = Math.max(LN_FEE_BUFFER_MIN, Math.floor(maxSats * LN_FEE_BUFFER_PERCENT / 100));
            maxSats = maxSats - feeBuffer;

            // Account for donation percentage (only for sat mints - fiat mint donation is calculated server-side)
            if (donate && !isFiatMint) {
                maxSats = Math.floor(maxSats / (1 + DONATION_PERCENT / 100));
            }

            document.getElementById('withdraw-amount').value = Math.max(0, maxSats);
            updateWithdrawInfo();
        }

        // Update donation amount display when withdraw amount changes
        function updateDonationAmount() {
            updateWithdrawInfo();
        }

        // Update export donation display
        function updateExportDonation() {
            const mintUnit = dashboardData?.mintUnit || 'sat';
            // Parse as smallest unit (cents for fiat, sats for bitcoin)
            const amountSmallest = parseAmount(document.getElementById('export-amount').value, mintUnit);
            const donate = document.getElementById('export-donate').checked;

            let donationAmount = 0;
            if (donate && amountSmallest > 0) {
                donationAmount = Math.max(1, Math.floor(amountSmallest * DONATION_PERCENT / 100));
                // Don't donate more than 10%
                donationAmount = Math.min(donationAmount, Math.floor(amountSmallest * 0.1));
            }
            // Display donation in user-friendly format
            document.getElementById('export-donate-amount').textContent = formatAmount(donationAmount, mintUnit);

            // Validate and update button state
            const exportBtn = document.getElementById('btn-confirm-export');
            const exportAvailable = dashboardData?.exportAvailable || 0;

            // Calculate max considering donation (in smallest unit)
            let maxAmountSmallest = exportAvailable;
            if (donate) {
                maxAmountSmallest = Math.floor(exportAvailable / (1 + DONATION_PERCENT / 100));
            }

            const isValid = amountSmallest > 0 && amountSmallest <= maxAmountSmallest;
            exportBtn.disabled = !isValid;
        }

        // Track export state for claiming detection
        let exportCheckInterval = null;
        let exportSecrets = null;

        async function handleExport(forceAmount = null) {
            const mintUnit = dashboardData?.mintUnit || 'sat';
            const amount = forceAmount !== null
                ? forceAmount
                : parseAmount(document.getElementById('export-amount').value, mintUnit);
            const donate = document.getElementById('export-donate').checked ? '1' : '0';

            const minAmount = isFiatUnit(mintUnit) ? 1 : 1; // 1 cent or 1 sat minimum
            if (!amount || amount < minAmount) {
                showToast('Please enter an amount', 'error');
                return;
            }

            if (!currentStoreId) {
                showToast('No store selected', 'error');
                return;
            }

            const exportBtn = document.getElementById('btn-confirm-export');
            const exportBtnOrigText = exportBtn.textContent;
            exportBtn.textContent = 'Processing, please wait...';
            exportBtn.disabled = true;

            try {
                let postData = `action=export_token&store_id=${encodeURIComponent(currentStoreId)}&amount=${amount}&donate=${donate}`;
                if (forceAmount !== null) {
                    postData += `&force_amount=${forceAmount}`;
                }

                const response = await postWithCsrf(adminUrl, postData);
                const result = await response.json();

                // Handle change-needed (exact change unavailable) - needs user confirmation
                // for a different amount. The server emits 'change_needed'. (A6)
                if (result.error === 'change_needed' || result.error === 'mint_unreachable_change_needed') {
                    const unitLabel = mintUnit.toUpperCase();
                    const requestedDisplay = formatAmount(result.requested, mintUnit);
                    const availableDisplay = formatAmount(result.available, mintUnit);

                    // Only say the mint is unreachable when the server actually said so;
                    // exact change can also be unavailable with a perfectly healthy mint.
                    const heading = result.mintUnreachable
                        ? 'Mint Unreachable - Offline Export\n\nThe mint is currently unreachable, so exact change cannot be provided.'
                        : 'Exact Change Unavailable\n\nThe coins in this wallet cannot be combined into exactly this amount.';

                    const confirmed = confirm(
                        `${heading}\n\n` +
                        `Requested: ${requestedDisplay} ${unitLabel}\n` +
                        `Available (closest match): ${availableDisplay} ${unitLabel}\n\n` +
                        `Export ${availableDisplay} ${unitLabel} instead?`
                    );

                    if (confirmed) {
                        // Re-submit with force_amount
                        exportBtn.textContent = exportBtnOrigText;
                        exportBtn.disabled = false;
                        handleExport(result.available);
                    } else {
                        showToast('Export cancelled. Try using "Max" for exact match.', 'info');
                        exportBtn.textContent = exportBtnOrigText;
                        exportBtn.disabled = false;
                    }
                    return;
                }

                if (response.ok && result.token) {
                    // Show result
                    document.getElementById('export-form').style.display = 'none';
                    document.getElementById('export-result').style.display = 'block';
                    document.getElementById('export-token').textContent = result.token;

                    // Store secrets for claim detection
                    exportSecrets = result.secrets;

                    // Show offline export notice or donation toast
                    if (result.offlineExport && result.mintUnreachable) {
                        setTimeout(() => {
                            showToast('Token exported offline (mint unreachable). Claim detection disabled.', 'info');
                        }, 500);
                        // Don't start claim detection - mint is unreachable
                    } else if (result.offlineExport) {
                        // Had exact change locally - mint wasn't needed but is reachable
                        // Start claim detection since mint is available
                        if (exportCheckInterval) clearInterval(exportCheckInterval);
                        exportCheckInterval = setInterval(checkIfTokenClaimed, 5000);
                    } else {
                        // Show donation toast if donation was made
                        if (result.donationSuccess && result.donated > 0) {
                            const unitLabel = mintUnit.toUpperCase();
                            setTimeout(() => {
                                showToast(`Thank you for your ${formatAmount(result.donated, mintUnit)} ${unitLabel} donation!`, 'success');
                            }, 500);
                        }

                        // Start checking if token has been claimed (every 5 seconds)
                        if (exportCheckInterval) clearInterval(exportCheckInterval);
                        exportCheckInterval = setInterval(checkIfTokenClaimed, 5000);
                    }

                    // Generate QR code (single or animated based on size)
                    const qrContainer = document.getElementById('export-qr');
                    qrContainer.innerHTML = '';

                    try {
                        // Check if we need animated QR based on token size
                        if (AnimatedQR.needsAnimation(result.token)) {
                            // Large token - use NUT-16 animated QR with UR encoding
                            // Keep the instance so closing the modal can stop its timer.
                            // Without that, every export left another interval running and
                            // a backgrounded mobile tab kept animating a token nobody
                            // could see.
                            if (activeAnimatedQr) {
                                activeAnimatedQr.destroy();
                            }
                            activeAnimatedQr = new AnimatedQR(qrContainer, {
                                frameRate: 200,
                                maxFragmentLen: 200,
                                qrSize: 280,
                                errorCorrection: 'M'
                            });

                            if (!activeAnimatedQr.encode(result.token)) {
                                throw new Error('Failed to encode animated QR');
                            }
                        } else {
                            // Small token - use single static QR
                            if (typeof QRious !== 'undefined') {
                                const canvas = document.createElement('canvas');
                                qrContainer.appendChild(canvas);

                                const maxSize = Math.min(280, window.innerWidth - 80);

                                new QRious({
                                    element: canvas,
                                    value: result.token,
                                    size: maxSize,
                                    backgroundAlpha: 1,
                                    foreground: '#000000',
                                    background: '#ffffff',
                                    level: 'L'
                                });
                            } else {
                                throw new Error('QR library not loaded');
                            }
                        }
                    } catch (e) {
                        console.error('QR generation failed:', e);
                        const warning = document.createElement('div');
                        warning.style.cssText = 'color: #888; text-align: center; padding: 2rem; font-size: 0.9rem;';
                        warning.textContent = 'QR code generation failed. Please copy the token below.';
                        qrContainer.appendChild(warning);
                    }

                    loadDashboard();
                } else {
                    showToast(result.error || 'Export failed', 'error');
                    exportBtn.textContent = exportBtnOrigText;
                    exportBtn.disabled = false;

                    // If sync happened, reload dashboard to show updated balance
                    if (result.sync) {
                        loadDashboard();
                    }
                }
            } catch (e) {
                showToast('Export failed', 'error');
                exportBtn.textContent = exportBtnOrigText;
                exportBtn.disabled = false;
            }
        }

        function copyToken() {
            const token = document.getElementById('export-token').textContent;
            navigator.clipboard.writeText(token).then(() => {
                showToast('Token copied!', 'success');
            });
        }

        // Fiat currencies the server accepts for a request (ExchangeRates::DASHBOARD_FIAT_CURRENCIES).
        const DASHBOARD_FIAT = <?php echo json_encode(ExchangeRates::DASHBOARD_FIAT_CURRENCIES); ?>;

        // Set up the Request modal for a store: its own unit first, then sats (for a
        // fiat-unit store), then the fiat currencies. Starts with the display currency.
        function updateAmountInputForStore(mintUnit, displayCurrency) {
            const unit = (mintUnit || 'sat').toLowerCase();
            const select = document.getElementById('request-currency');
            select.innerHTML = '';
            const codes = [unit];
            if (unit !== 'sat' && unit !== 'msat') codes.push('sat');
            DASHBOARD_FIAT.forEach(c => { if (c.toLowerCase() !== unit) codes.push(c); });
            codes.forEach(code => {
                const opt = document.createElement('option');
                opt.value = code;
                opt.textContent = code.toUpperCase();
                select.appendChild(opt);
            });
            select.value = displayCurrency && codes.includes(displayCurrency) ? displayCurrency : unit;
            updateRequestCurrency();
        }

        function requestStoreUnit() {
            const store = dashboardData?.stores?.find(s => s.id === currentStoreId);
            return (store?.mint_unit || 'sat').toLowerCase();
        }

        // Input step and placeholder for the selected currency, then a fresh preview.
        function updateRequestCurrency() {
            const currency = document.getElementById('request-currency').value || requestStoreUnit();
            const amountInput = document.getElementById('request-amount');
            const step = inputStep(currency);
            amountInput.placeholder = step === '1' ? '100' : (unitDecimals(currency) > 2 ? '0.0001' : '1.00');
            amountInput.min = step;
            amountInput.step = step;
            document.getElementById('request-amount-label').textContent = 'Amount';
            scheduleRequestPreview();
        }

        // The server's price for what is typed: { key, data } once it answers.
        let requestPreview = null;
        let requestPreviewTimer = null;
        let requestPreviewSeq = 0;

        function requestPreviewKey() {
            return [currentStoreId, document.getElementById('request-amount').value.trim(),
                document.getElementById('request-currency').value].join('|');
        }

        function scheduleRequestPreview() {
            clearTimeout(requestPreviewTimer);
            requestPreviewTimer = setTimeout(() => { loadRequestPreview(); }, 350);
        }

        function renderRequestConversion(text, isError) {
            const el = document.getElementById('request-conversion');
            el.textContent = text || '';
            el.style.display = text ? '' : 'none';
            el.style.color = isError ? '#e53e3e' : '';
            document.getElementById('btn-generate-request').disabled = !!isError;
        }

        function describePreview(p) {
            const unit = p.mintUnit.toUpperCase();
            let text = `Customer pays ${formatAmount(p.amountInMintUnit, p.mintUnit)} ${unit}`;
            const parts = [];
            (p.rates || []).forEach(r => {
                const price = Number(r.rate).toLocaleString(undefined, { maximumFractionDigits: 2 });
                const age = r.ageSeconds < 60 ? 'just now' : `${Math.round(r.ageSeconds / 60)} min ago`;
                parts.push(`1 BTC = ${price} ${r.currency} (rate from ${age}`
                    + (r.stale ? ', price sources are not answering right now' : '') + ')');
            });
            if (p.feePercent > 0) parts.push(`includes your ${p.feePercent}% conversion fee`);
            if (parts.length) text += ` · ${parts.join(' · ')}`;
            return text + '. The rate is checked again when you continue.';
        }

        // Ask the server what the request would cost. Only for a currency other than the
        // store's own: that needs an exchange rate, and the operator should see the
        // result before the customer does.
        async function loadRequestPreview() {
            const amount = document.getElementById('request-amount').value.trim();
            const currency = document.getElementById('request-currency').value;
            const key = requestPreviewKey();
            requestPreview = null;
            if (!currentStoreId || currency.toLowerCase() === requestStoreUnit()) {
                renderRequestConversion('', false);
                return null;
            }
            if (!amount || !(parseFloat(amount) > 0)) {
                renderRequestConversion(`Enter an amount in ${currency.toUpperCase()}; it is converted at the current rate.`, false);
                return null;
            }
            const seq = ++requestPreviewSeq;
            renderRequestConversion('Checking the exchange rate…', false);
            try {
                const response = await fetch(`${adminUrl}?api=price_preview&store_id=${encodeURIComponent(currentStoreId)}`
                    + `&amount=${encodeURIComponent(amount)}&currency=${encodeURIComponent(currency)}`);
                const data = await response.json().catch(() => ({}));
                if (seq !== requestPreviewSeq) return null; // a newer request is on its way
                if (!response.ok) {
                    renderRequestConversion(data.error || 'Could not convert this amount.', true);
                    return null;
                }
                requestPreview = { key, data };
                renderRequestConversion(describePreview(data), false);
                return requestPreview;
            } catch (e) {
                if (seq === requestPreviewSeq) renderRequestConversion('Could not reach the server to convert this amount.', true);
                return null;
            }
        }

        async function handleGenerateRequest() {
            const storeId = currentStoreId;
            const amountText = document.getElementById('request-amount').value.trim();
            const amount = parseFloat(amountText);
            const memo = document.getElementById('request-memo').value;

            if (!storeId) {
                showToast('Please select a store first', 'error');
                return;
            }

            const mintUnit = requestStoreUnit();
            const currency = document.getElementById('request-currency').value || mintUnit;
            const minAmount = parseFloat(inputStep(currency));

            if (!amount || amount < minAmount) {
                showToast('Please enter an amount', 'error');
                return;
            }

            // A converted amount is shown before it is requested. The server prices it
            // again; what it gets from here is only the figure the operator saw.
            let expected = '';
            if (currency.toLowerCase() !== mintUnit) {
                clearTimeout(requestPreviewTimer);
                const preview = (requestPreview && requestPreview.key === requestPreviewKey())
                    ? requestPreview : await loadRequestPreview();
                if (!preview) return; // the error is shown under the amount
                expected = String(preview.data.amountInMintUnit);
            }

            const button = document.getElementById('btn-generate-request');
            button.disabled = true;
            try {
                // Create the invoice server-side (admin session + CSRF). The internal
                // API key stays on the server and is never exposed to the browser.
                const params = `action=create_invoice`
                    + `&store_id=${encodeURIComponent(storeId)}`
                    + `&amount=${encodeURIComponent(amountText)}`
                    + `&currency=${encodeURIComponent(currency)}`
                    + `&expected_amount=${encodeURIComponent(expected)}`
                    + `&memo=${encodeURIComponent(memo || '')}`
                    + `&redirect=${encodeURIComponent(window.location.href.split('?')[0])}`;
                const response = await postWithCsrf(adminUrl, params);
                const result = await response.json();

                if (response.status === 409 && result.code === 'rate_changed' && result.preview) {
                    requestPreview = { key: requestPreviewKey(), data: result.preview };
                    renderRequestConversion(describePreview(result.preview), false);
                    showToast(result.error, 'error');
                    return;
                }
                if (response.ok && result.checkoutLink) {
                    window.location.href = result.checkoutLink;
                } else {
                    showToast(result.message || result.error || 'Failed to create invoice', 'error');
                }
            } catch (e) {
                console.error('Invoice creation failed:', e);
                showToast('Failed to create invoice', 'error');
            } finally {
                button.disabled = false;
            }
        }

        // "≈ 12.34 EUR" under the balance of a store that holds sats, in its display
        // currency. Approximate and for this dashboard only.
        let balanceFiatSeq = 0;
        async function renderBalanceFiat() {
            const el = document.getElementById('balance-fiat');
            const seq = ++balanceFiatSeq;
            const store = dashboardData?.stores?.find(s => s.id === currentStoreId);
            const currency = store?.display_currency;
            const sats = dashboardData?.balanceInSats;
            if (!store || !DASHBOARD_FIAT.includes(currency) || isFiatUnit(store.mint_unit) || typeof sats !== 'number') {
                el.style.display = 'none';
                return;
            }
            try {
                const response = await fetch(`${adminUrl}?api=display_rate&store_id=${encodeURIComponent(store.id)}`);
                const data = await response.json().catch(() => ({}));
                if (seq !== balanceFiatSeq) return;
                if (!response.ok || !data.rate || data.currency !== currency) {
                    el.style.display = 'none';
                    return;
                }
                const value = sats * data.rate / 1e8;
                let text;
                try {
                    text = new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(value);
                } catch (e) {
                    text = `${value.toFixed(2)} ${currency}`;
                }
                el.textContent = `≈ ${text}`;
                el.title = `At 1 BTC = ${Number(data.rate).toLocaleString()} ${currency}`;
                el.style.display = '';
            } catch (e) {
                if (seq === balanceFiatSeq) el.style.display = 'none';
            }
        }

        async function saveAutoMelt() {
            if (!currentStoreId) {
                showToast('No store selected', 'error');
                return;
            }
            const mintUnit = dashboardData?.mintUnit || 'sat';
            const address = document.getElementById('auto-melt-address').value;
            const enabled = document.getElementById('auto-melt-enabled').checked ? '1' : '0';
            // Convert threshold to smallest unit (cents for fiat)
            const threshold = parseAmount(document.getElementById('auto-melt-threshold').value, mintUnit);

            try {
                const response = await postWithCsrf(adminUrl,
                    `action=save_auto_melt&store_id=${encodeURIComponent(currentStoreId)}&address=${encodeURIComponent(address)}&enabled=${enabled}&threshold=${threshold}`
                );

                const result = await response.json();

                if (response.ok) {
                    showToast(result.message ? 'Saved. ' + result.message : 'Settings saved!', 'success');
                } else {
                    showToast(result.error || 'Failed to save', 'error');
                }
            } catch (e) {
                showToast('Failed to save settings', 'error');
            }
        }

        async function saveExchangeSettings() {
            if (!currentStoreId) {
                showToast('No store selected', 'error');
                return;
            }

            const primaryProvider = document.getElementById('price-provider-primary').value;
            const secondaryProvider = document.getElementById('price-provider-secondary').value;
            const exchangeFee = document.getElementById('exchange-fee-percent').value;
            const displayCurrency = document.getElementById('display-currency').value;

            try {
                const response = await postWithCsrf(adminUrl,
                    `action=update_store&store_id=${encodeURIComponent(currentStoreId)}&price_provider_primary=${encodeURIComponent(primaryProvider)}&price_provider_secondary=${encodeURIComponent(secondaryProvider)}&exchange_fee_percent=${encodeURIComponent(exchangeFee)}`
                    + `&display_currency=${encodeURIComponent(displayCurrency)}`
                );

                const result = await response.json();

                if (response.ok) {
                    showToast('Exchange settings saved!', 'success');
                    const saved = dashboardData?.stores?.find(s => s.id === currentStoreId);
                    if (saved) saved.display_currency = displayCurrency || null;
                    renderBalanceFiat();
                } else {
                    showToast(result.error || 'Failed to save', 'error');
                }
            } catch (e) {
                showToast('Failed to save exchange settings', 'error');
            }
        }

        // URL Mode settings (standalone deployments only)
        let urlModeTestResults = { direct: null, router: null };

        function initUrlModeSettings() {
            if (urlModeConfig.isWordPress) return; // WordPress uses its own routing

            // Set the current mode radio button based on saved config
            // Detection only runs when user clicks "Recheck" button
            const radio = document.getElementById('url-mode-' + urlModeConfig.currentMode);
            if (radio) radio.checked = true;
        }

        async function detectUrlMode() {
            const directStatus = document.getElementById('url-mode-direct-status');
            const routerStatus = document.getElementById('url-mode-router-status');

            if (!directStatus || !routerStatus) return;

            directStatus.textContent = 'Testing...';
            directStatus.style.color = 'var(--text-secondary)';
            routerStatus.textContent = 'Testing...';
            routerStatus.style.color = 'var(--text-secondary)';

            if (urlModeConfig.isWordPress) return;

            const baseUrl = urlModeConfig.baseUrl;

            // Test both URLs in parallel
            // Direct mode routes /api/v1/* to api.php via nginx/Apache rewrite
            // Router mode routes everything through router.php
            const tests = await Promise.all([
                testUrlEndpoint(baseUrl + '/api/v1/server/info'),
                testUrlEndpoint(baseUrl + '/router.php/api/v1/server/info')
            ]);

            urlModeTestResults.direct = tests[0];
            urlModeTestResults.router = tests[1];

            // Update status indicators
            if (tests[0]) {
                directStatus.textContent = 'Working';
                directStatus.style.color = 'var(--success)';
            } else {
                directStatus.textContent = 'Not working';
                directStatus.style.color = 'var(--text-secondary)';
            }

            if (tests[1]) {
                routerStatus.textContent = 'Working';
                routerStatus.style.color = 'var(--success)';
            } else {
                routerStatus.textContent = 'Not working';
                routerStatus.style.color = 'var(--text-secondary)';
            }
        }

        async function testUrlEndpoint(url) {
            try {
                const response = await fetch(url, { method: 'GET', mode: 'same-origin' });
                return response.status === 200;
            } catch (e) {
                return false;
            }
        }

        async function saveUrlMode() {
            const selectedMode = document.querySelector('input[name="url_mode"]:checked')?.value;
            if (!selectedMode) {
                showToast('Please select a URL mode', 'error');
                return;
            }

            // Warn if selected mode isn't working
            if (!urlModeTestResults[selectedMode]) {
                if (!confirm('The selected URL mode does not appear to be working. Save anyway?')) {
                    return;
                }
            }

            try {
                const response = await postWithCsrf(adminUrl, `action=save_url_mode&mode=${encodeURIComponent(selectedMode)}`);
                const result = await response.json();

                if (response.ok && result.success) {
                    // Update the displayed server URL
                    const urlEl = document.getElementById('current-server-url');
                    if (urlEl) urlEl.textContent = result.serverUrl;

                    // Update global URL variables so all components use new URL
                    serverUrl = result.serverUrl;
                    API_BASE_URL = result.serverUrl.replace(/\/$/, '');  // Ensure no trailing slash

                    showToast('URL mode saved!', 'success');
                } else {
                    showToast(result.error || 'Failed to save URL mode', 'error');
                }
            } catch (e) {
                showToast('Failed to save URL mode', 'error');
            }
        }

        function savePin() {
            const newPin = document.getElementById('new-pin').value;
            const confirmPin = document.getElementById('confirm-pin').value;

            if (newPin.length !== 4 || !/^\d{4}$/.test(newPin)) {
                showToast('PIN must be 4 digits', 'error');
                return;
            }

            if (newPin !== confirmPin) {
                showToast('PINs do not match', 'error');
                return;
            }

            localStorage.setItem(STORAGE_PIN, newPin);
            showToast('PIN saved!', 'success');
            closeModal('modal-pin-setup');
        }

        function initBackupControls() {
            for (const [buttonId, resultId] of [['data-folder-move-btn', 'data-folder-move-result'],
                ['exposure-move-btn', 'exposure-move-result']]) {
                const moveBtn = document.getElementById(buttonId);
                if (moveBtn) {
                    moveBtn.addEventListener('click', () => moveDataFolder(document.getElementById(resultId), moveBtn));
                }
            }
            const revealBtn = document.getElementById('reveal-seed-btn');
            const hideBtn = document.getElementById('hide-seed-btn');
            const backupBtn = document.getElementById('download-backup-btn');
            const box = document.getElementById('seed-reveal-box');
            const text = document.getElementById('seed-reveal-text');

            if (revealBtn) {
                revealBtn.addEventListener('click', async () => {
                    if (!currentStoreId) {
                        showToast('Select a store first', 'error');
                        return;
                    }
                    const password = prompt(isWordPressMode
                        ? 'Enter your WordPress password to show the seed phrase:'
                        : 'Re-enter your admin password to show the seed phrase:');
                    if (!password) return;

                    const response = await postWithCsrf(
                        adminUrl,
                        `action=reveal_seed&store_id=${encodeURIComponent(currentStoreId)}`
                        + `&password=${encodeURIComponent(password)}`
                    );
                    const result = await response.json().catch(() => ({}));
                    if (!response.ok) {
                        showToast(result.error || 'Could not show the seed phrase', 'error');
                        return;
                    }
                    text.textContent = result.seedPhrase;
                    box.style.display = 'block';
                });
            }

            const kit = (format) => {
                if (!currentStoreId) {
                    showToast('Select a store first', 'error');
                    return;
                }
                const password = prompt(isWordPressMode
                    ? 'Enter your WordPress password to make the recovery sheet:'
                    : 'Re-enter your admin password to make the recovery sheet:');
                if (!password) return;
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = adminUrl;
                form.style.display = 'none';
                if (format === 'html') form.target = '_blank';
                [['action', 'recovery_kit'], ['format', format], ['store_id', currentStoreId],
                 ['password', password], ['csrf_token', getCsrfToken()]].forEach(([name, value]) => {
                    const field = document.createElement('input');
                    field.type = 'hidden';
                    field.name = name;
                    field.value = value;
                    form.appendChild(field);
                });
                document.body.appendChild(form);
                form.submit();
                form.remove();
                setTimeout(() => loadDashboard && loadDashboard(), 1500);
            };
            document.getElementById('recovery-sheet-btn')?.addEventListener('click', () => kit('html'));
            document.getElementById('recovery-file-btn')?.addEventListener('click', () => kit('text'));

            if (hideBtn) {
                hideBtn.addEventListener('click', () => {
                    text.textContent = '';
                    box.style.display = 'none';
                });
            }

            if (backupBtn) {
                backupBtn.addEventListener('click', async () => {
                    const password = prompt(isWordPressMode
                        ? 'Enter your WordPress password to download a backup:'
                        : 'Re-enter your admin password to download a backup:');
                    if (!password) return;

                    // The response is a file, so post a real form rather than fetch().
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = adminUrl;
                    form.style.display = 'none';
                    [['action', 'download_backup'], ['password', password], ['csrf_token', getCsrfToken()]]
                        .forEach(([name, value]) => {
                            const field = document.createElement('input');
                            field.type = 'hidden';
                            field.name = name;
                            field.value = value;
                            form.appendChild(field);
                        });
                    document.body.appendChild(form);
                    form.submit();
                    form.remove();
                });
            }
        }

        async function logout() {
            await postWithCsrf(adminUrl, 'action=logout');

            localStorage.removeItem(STORAGE_AUTH);
            localStorage.removeItem(STORAGE_PIN);

            // In WordPress mode the standalone PHP session is not what authorizes the
            // operator — the WP cookie is. Destroying only the former let a reload walk
            // straight back in, so finish the job through WordPress's own logout.
            if (WP_LOGOUT_URL) {
                window.location.href = WP_LOGOUT_URL;
                return;
            }
            location.reload();
        }

        function lock() {
            document.getElementById('app').classList.remove('visible');
            document.getElementById('lock-screen').classList.remove('hidden');
            // Be honest about what this does: the server session is still open, so
            // another tab or a direct request can still perform admin operations.
            const note = document.getElementById('lock-note');
            if (note) note.style.display = 'block';
            pin = '';
            document.querySelectorAll('.pin-dot').forEach(dot => {
                dot.classList.remove('filled');
            });

            // Check if PIN is set
            const storedPin = localStorage.getItem(STORAGE_PIN);
            if (storedPin) {
                document.getElementById('pin-pad').style.display = 'grid';
                document.getElementById('pin-dots').style.display = 'flex';
                document.querySelector('.lock-subtitle').textContent = 'Enter PIN to unlock';
            }
        }

        // ===============================
        // Mint Discovery Functions
        // ===============================
        let mintDiscoveryInstance = null;
        let discoveredMints = [];
        let discoveryCallback = null;
        let discoveryContext = null;

        function openBackupMintDiscovery(storeId, storeName) {
            discoveryContext = 'backup';
            discoveryCallback = (url) => {
                document.getElementById('backup-mint-url').value = url;
            };
            openMintDiscoveryModal();
        }

        let mintDisclaimerAcknowledged = false;

        function openMintDiscoveryModal() {
            document.getElementById('mint-discovery-modal').style.display = 'flex';
            // Reset disclaimer checkbox state when opening
            const checkbox = document.getElementById('mint-disclaimer-checkbox');
            if (checkbox) {
                checkbox.checked = false;
                mintDisclaimerAcknowledged = false;
            }
            // Auto-start discovery
            startMintDiscovery();
        }

        function onMintDisclaimerChange(checkbox) {
            mintDisclaimerAcknowledged = checkbox.checked;
            updateMintSelectButtons();
        }

        function updateMintSelectButtons() {
            const buttons = document.querySelectorAll('#mint-discovery-list button');
            buttons.forEach(btn => {
                btn.disabled = !mintDisclaimerAcknowledged;
                btn.style.opacity = mintDisclaimerAcknowledged ? '1' : '0.5';
                btn.style.cursor = mintDisclaimerAcknowledged ? 'pointer' : 'not-allowed';
            });
        }

        function closeMintDiscoveryModal() {
            document.getElementById('mint-discovery-modal').style.display = 'none';
            if (mintDiscoveryInstance) {
                mintDiscoveryInstance.close();
                mintDiscoveryInstance = null;
            }
        }

        async function startMintDiscovery() {
            const listEl = document.getElementById('mint-discovery-list');
            const loadingEl = document.getElementById('mint-discovery-loading');
            const statusEl = document.getElementById('mint-discovery-status');

            loadingEl.style.display = 'block';
            listEl.innerHTML = '';
            statusEl.textContent = 'Connecting to Nostr relays...';

            if (typeof MintDiscovery === 'undefined') {
                statusEl.textContent = 'Error: MintDiscovery library not loaded';
                loadingEl.style.display = 'none';
                return;
            }

            try {
                mintDiscoveryInstance = MintDiscovery.create({
                    httpTimeout: 8000,
                    nostrTimeout: 15000
                });

                discoveredMints = await mintDiscoveryInstance.discover({
                    onProgress: (progress) => {
                        if (progress.phase === 'nostr' && progress.step === 'mint-info') {
                            statusEl.textContent = 'Fetching mint announcements...';
                        } else if (progress.phase === 'nostr' && progress.step === 'reviews') {
                            statusEl.textContent = 'Fetching reviews...';
                        } else if (progress.phase === 'http') {
                            statusEl.textContent = 'Checking mint status...';
                        }
                    }
                });

                loadingEl.style.display = 'none';
                statusEl.textContent = `Found ${discoveredMints.length} mints`;
                renderDiscoveredMints();
            } catch (error) {
                loadingEl.style.display = 'none';
                statusEl.textContent = 'Error: ' + error.message;
            }
        }

        function getUnitsFromMintInfo(info) {
            if (!Array.isArray(info?.nuts?.[4]?.methods)) return [];
            // Mint-supplied; keep only short plain strings so a "unit" cannot smuggle markup.
            return [...new Set(
                info.nuts[4].methods
                    .map(m => m?.unit)
                    .filter(u => typeof u === 'string' && /^[a-z0-9]{1,16}$/i.test(u))
            )];
        }

        function renderDiscoveryStars(rating) {
            if (rating === null || rating === undefined) return '---';
            const full = Math.floor(rating);
            let html = '<span style="color: #FFC107;">';
            for (let i = 0; i < full; i++) html += '\u2605';
            for (let i = full; i < 5; i++) html += '\u2606';
            html += '</span> ' + rating.toFixed(1);
            return html;
        }

        function filterDiscoveredMints() {
            renderDiscoveredMints();
        }

        /**
         * Build the discovery list as DOM nodes.
         *
         * Every field here comes from a mint announced over Nostr — a stranger — so none
         * of it may reach innerHTML. Uppercasing a unit does not sanitize it (numeric
         * character references and attribute-less handlers survive the transform), and
         * an escaped URL inside an inline onclick is still inside a JavaScript string.
         */
        function renderDiscoveredMints() {
            const listEl = document.getElementById('mint-discovery-list');
            const filterUnit = document.getElementById('mint-discovery-unit-filter').value;
            const searchText = document.getElementById('mint-discovery-search').value.toLowerCase().trim();

            let filtered = discoveredMints.filter(m => {
                if (typeof m?.url !== 'string') return false;
                if (filterUnit) {
                    const units = getUnitsFromMintInfo(m.info);
                    if (!units.includes(filterUnit)) return false;
                }
                if (searchText) {
                    const name = (typeof m.info?.name === 'string' ? m.info.name : '').toLowerCase();
                    const url = m.url.toLowerCase();
                    if (!name.includes(searchText) && !url.includes(searchText)) return false;
                }
                return true;
            });

            listEl.textContent = '';

            if (filtered.length === 0) {
                const empty = document.createElement('p');
                empty.style.cssText = 'color: var(--text-secondary); text-align: center; padding: 2rem;';
                empty.textContent = 'No mints found';
                listEl.appendChild(empty);
                return;
            }

            filtered.forEach(m => {
                const name = typeof m.info?.name === 'string' ? m.info.name : 'Unknown Mint';
                const isOnline = !m.error && m.info;
                const units = getUnitsFromMintInfo(m.info);

                const card = document.createElement('div');
                card.style.cssText = 'background: var(--card-bg); border: 1px solid var(--border); border-radius: 8px; padding: 1rem; margin-bottom: 0.75rem;';

                const header = document.createElement('div');
                header.style.cssText = 'display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem;';

                const rating = document.createElement('div');
                rating.style.fontSize = '0.9rem';
                // Stars are our own markup with a numeric rating, never mint-supplied text.
                rating.innerHTML = renderDiscoveryStars(m.averageRating);
                const reviews = document.createElement('span');
                reviews.style.cssText = 'color: var(--text-secondary); font-size: 0.8rem; margin-left: 0.25rem;';
                reviews.textContent = `(${Number(m.reviewsCount) || 0})`;
                rating.appendChild(reviews);

                const status = document.createElement('span');
                status.style.cssText = `font-size: 0.8rem; color: ${isOnline ? 'var(--accent)' : 'var(--danger)'};`;
                status.textContent = isOnline ? '\u25CF Online' : '\u25CB Offline';

                header.append(rating, status);

                const title = document.createElement('h4');
                title.style.cssText = 'margin: 0 0 0.25rem 0; font-size: 1rem;';
                title.textContent = name;

                const url = document.createElement('p');
                url.style.cssText = 'font-size: 0.8rem; color: var(--text-secondary); margin: 0 0 0.5rem 0; word-break: break-all;';
                url.textContent = m.url;

                const unitsEl = document.createElement('div');
                unitsEl.style.cssText = 'font-size: 0.8rem; color: var(--text-secondary); margin-bottom: 0.75rem;';
                unitsEl.textContent = units.length > 0
                    ? units.map(u => String(u).toUpperCase()).join(' \u2022 ')
                    : 'Unknown units';

                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-full';
                button.style.fontSize = '0.85rem';
                button.textContent = 'Select';
                button.addEventListener('click', () => selectDiscoveredMint(m.url));

                card.append(header, title, url, unitsEl, button);
                listEl.appendChild(card);
            });

            const statusEl = document.getElementById('mint-discovery-status');
            statusEl.textContent = `Showing ${filtered.length} of ${discoveredMints.length} mints`;

            // Update button states based on disclaimer checkbox
            updateMintSelectButtons();
        }

        function selectDiscoveredMint(url) {
            if (discoveryCallback) {
                discoveryCallback(url);
            }
            closeMintDiscoveryModal();
        }

        async function showStoreDetails(storeId, storeName) {
            document.getElementById('store-modal-title').textContent = storeName;

            // Load API keys and backup mints in parallel
            const [keysRes, mintsRes] = await Promise.all([
                fetch(`${adminUrl}?api=api_keys&store_id=${storeId}`),
                fetch(`${adminUrl}?api=get_backup_mints&store_id=${storeId}`)
            ]);
            const keys = await keysRes.json();
            const backupMintsRes = await mintsRes.json();
            const backupMints = Array.isArray(backupMintsRes) ? backupMintsRes : [];

            // Get store info from dashboardData
            const store = dashboardData?.stores?.find(s => s.id === storeId);
            const mintUrl = store?.mint_url || 'Not configured';
            // Escaped: the unit is whatever the mint advertised.
            const mintUnit = escapeHtml((store?.mint_unit || 'sat').toUpperCase());

            // Build pairing URL for testing
            const pairingParams = new URLSearchParams({
                applicationName: 'Test Connection',
                'permissions[]': 'btcpay.store.cancreateinvoice',
                strict: 'true'
            });
            const pairingUrl = serverUrl + '/api-keys/authorize?' + pairingParams.toString();

            const content = `
                <div class="card-body" style="max-height: 70vh; overflow-y: auto;">
                    <p style="color: var(--text-secondary); margin-bottom: 1rem;">Store ID: ${storeId}</p>

                    <!-- Mint Configuration -->
                    <div style="background: var(--card-bg); border: 1px solid var(--border); border-radius: 8px; padding: 1rem; margin-bottom: 1.5rem;">
                        <h4 style="margin-bottom: 0.75rem;">Mint Configuration</h4>
                        <div style="margin-bottom: 0.5rem;">
                            <span style="color: var(--text-secondary); font-size: 0.85rem;">Primary Mint:</span>
                            <code style="display: block; background: rgba(0,0,0,0.3); padding: 0.5rem; border-radius: 4px; font-size: 0.75rem; word-break: break-all; margin-top: 0.25rem;">
                                ${escapeHtml(mintUrl)}
                            </code>
                        </div>
                        <div>
                            <span style="color: var(--text-secondary); font-size: 0.85rem;">Unit:</span>
                            <span style="font-weight: 500; margin-left: 0.5rem;">${mintUnit}</span>
                        </div>
                    </div>

                    <!-- Backup Mints -->
                    <div style="background: var(--card-bg); border: 1px solid var(--border); border-radius: 8px; padding: 1rem; margin-bottom: 1.5rem;">
                        <h4 style="margin-bottom: 0.5rem;">Backup Mints</h4>
                        <p style="font-size: 0.8rem; color: var(--text-secondary); margin-bottom: 0.75rem;">
                            Fallback mints used if primary is unavailable
                        </p>
                        <div id="backup-mints-list">
                            ${backupMints.length === 0 ? '<p style="color: var(--text-secondary); font-size: 0.85rem;">No backup mints configured</p>' :
                                backupMints.map(m => `
                                    <div style="display: flex; justify-content: space-between; align-items: center; padding: 0.5rem; background: rgba(0,0,0,0.2); border-radius: 4px; margin-bottom: 0.5rem;">
                                        <div style="flex: 1; overflow: hidden;">
                                            <code style="font-size: 0.7rem; word-break: break-all;">${escapeHtml(m.mint_url)}</code>
                                            <span style="opacity: 0.6; font-size: 0.75rem; margin-left: 0.5rem;">(${escapeHtml(String(m.unit || '').toUpperCase())})</span>
                                        </div>
                                        <div style="display: flex; gap: 0.35rem; margin-left: 0.5rem;">
                                            ${Number(m.enabled) === 1 ? '' : `<button class="btn btn-secondary" style="padding: 0.2rem 0.4rem; font-size: 0.7rem;"
                                                    data-mint-id="${Number(m.id)}" data-store-id="${escapeHtml(storeId)}" data-store-name="${escapeHtml(storeName)}"
                                                    onclick="retryBackupMint(Number(this.dataset.mintId), this.dataset.storeId, this.dataset.storeName)">Retry recovery</button>`}
                                            <button class="btn btn-danger" style="padding: 0.2rem 0.4rem; font-size: 0.7rem;"
                                                    data-mint-id="${Number(m.id)}" data-store-id="${escapeHtml(storeId)}" data-store-name="${escapeHtml(storeName)}"
                                                    onclick="removeBackupMint(Number(this.dataset.mintId), this.dataset.storeId, this.dataset.storeName)">Remove</button>
                                        </div>
                                    </div>
                                `).join('')
                            }
                        </div>
                        <div id="add-backup-mint-form" style="display: none; margin-top: 0.75rem; padding-top: 0.75rem; border-top: 1px solid var(--border);">
                            <div style="display: flex; gap: 0.5rem; margin-bottom: 0.5rem;">
                                <input type="url" id="backup-mint-url" class="form-input" placeholder="https://mint.example.com" style="flex: 1; font-size: 0.85rem;">
                                <button class="btn btn-secondary" style="font-size: 0.8rem; white-space: nowrap;" data-store-id="${escapeHtml(storeId)}" data-store-name="${escapeHtml(storeName)}" onclick="openBackupMintDiscovery(this.dataset.storeId, this.dataset.storeName)">Discover</button>
                            </div>
                            <div style="display: flex; gap: 0.5rem;">
                                <button class="btn btn-full" style="font-size: 0.8rem;" data-store-id="${escapeHtml(storeId)}" data-store-name="${escapeHtml(storeName)}" onclick="addBackupMint(this.dataset.storeId, this.dataset.storeName)">Add</button>
                                <button class="btn btn-secondary" style="font-size: 0.8rem;" onclick="document.getElementById('add-backup-mint-form').style.display='none'">Cancel</button>
                            </div>
                        </div>
                        <button class="btn btn-secondary btn-full" style="margin-top: 0.5rem; font-size: 0.85rem;" onclick="document.getElementById('add-backup-mint-form').style.display='block'">
                            + Add Backup Mint
                        </button>
                    </div>

                    <!-- E-commerce Integration -->
                    <div style="background: var(--card-bg); border: 1px solid var(--primary); border-radius: 8px; padding: 1rem; margin-bottom: 1.5rem;">
                        <h4 style="margin-bottom: 0.5rem; color: var(--primary);">E-commerce Integration</h4>
                        <p style="font-size: 0.85rem; color: var(--text-secondary); margin-bottom: 0.75rem;">
                            Enter this URL in your BTCPay plugin settings:
                        </p>
                        <code style="display: block; background: rgba(0,0,0,0.3); padding: 0.5rem; border-radius: 4px; font-size: 0.8rem; word-break: break-all; user-select: all; margin-bottom: 0.75rem;">
                            ${escapeHtml(serverUrl)}
                        </code>
                        <p style="font-size: 0.8rem; color: var(--text-secondary); margin-bottom: 0.5rem;">
                            Most plugins (WooCommerce, etc.) will redirect here to pair automatically.
                        </p>
                        <a href="${escapeHtml(pairingUrl)}" class="btn" style="display: inline-block; font-size: 0.8rem; padding: 0.4rem 0.75rem;">
                            Test Pairing Flow
                        </a>
                    </div>

                    <h4 style="margin-bottom: 0.5rem;">API Keys</h4>
                    ${keys.length === 0 ? '<p style="color: var(--text-secondary);">No API keys yet</p>' :
                        keys.map(k => `
                            <div style="display: flex; justify-content: space-between; align-items: center; padding: 0.5rem 0; border-bottom: 1px solid var(--border);">
                                <span>${escapeHtml(k.label) || 'API Key'} <small style="color: var(--text-secondary);">(${apiKeyAccess(k)})</small></span>
                                ${k.label === 'Internal (Dashboard)' ? '' : `<button class="btn btn-danger" style="padding: 0.25rem 0.5rem; font-size: 0.75rem;"
                                        onclick="deleteApiKey('${k.id}', '${storeId}')">Delete</button>`}
                            </div>
                        `).join('')
                    }

                    <button class="btn btn-full" style="margin-top: 1rem;" onclick="createApiKey('${storeId}')">
                        + Create API Key Manually
                    </button>

                    <button class="btn btn-danger btn-full" style="margin-top: 0.5rem;" onclick="deleteStore('${storeId}')">
                        Delete Store
                    </button>
                </div>
            `;

            document.getElementById('store-modal-content').innerHTML = content;
            openModal('modal-store');
        }

        async function addBackupMint(storeId, storeName) {
            const mintUrl = document.getElementById('backup-mint-url').value.trim();
            if (!mintUrl) {
                showToast('Please enter a mint URL', 'error');
                return;
            }

            // Get the store's unit
            const store = dashboardData?.stores?.find(s => s.id === storeId);
            const unit = store?.mint_unit || 'sat';

            try {
                const response = await postWithCsrf(adminUrl,
                    `action=add_backup_mint&store_id=${storeId}&mint_url=${encodeURIComponent(mintUrl)}&unit=${unit}`
                );

                const result = await response.json();

                if (response.ok) {
                    showToast(result.warning ? 'Backup mint added. ' + result.warning : 'Backup mint added!', 'success');
                    showStoreDetails(storeId, storeName);
                } else {
                    showToast(result.error || 'Failed to add backup mint', 'error');
                    if (result.error && result.error.includes('saved but disabled')) {
                        showStoreDetails(storeId, storeName);
                    }
                }
            } catch (e) {
                showToast('Failed to add backup mint', 'error');
            }
        }

        async function retryBackupMint(mintId, storeId, storeName) {
            try {
                const response = await postWithCsrf(
                    adminUrl,
                    `action=update_backup_mint&id=${mintId}&enabled=1`
                );
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(result.error || 'Recovery did not finish');
                }
                showToast('Backup mint recovery completed', 'success');
                showStoreDetails(storeId, storeName);
            } catch (e) {
                showToast(e.message || 'Backup mint recovery failed', 'error');
            }
        }

        async function removeBackupMint(mintId, storeId, storeName) {
            if (!confirm('Remove this backup mint?')) return;

            try {
                // The old code ignored the response, so a refusal looked like a success
                // and the operator believed a mint holding funds had been removed.
                const response = await postWithCsrf(adminUrl, `action=remove_backup_mint&id=${mintId}`);
                const result = await response.json().catch(() => ({}));
                if (!response.ok) {
                    alert(result.message || result.error || 'Failed to remove backup mint');
                    return;
                }
                showToast('Backup mint removed', 'success');
                showStoreDetails(storeId, storeName);
            } catch (e) {
                showToast('Failed to remove backup mint', 'error');
            }
        }

        function apiKeyAccess(key) {
            let perms = [];
            try { perms = JSON.parse(key.permissions) || []; } catch (e) {}
            if (perms.includes('*')) return 'full access';
            if (perms.length === 1 && perms[0].startsWith('btcpay.store.cancreateinvoice')) return 'can only ask for payments';
            return 'shop connection';
        }

        function createApiKey(storeId) {
            document.getElementById('modal-apikey-title').textContent = 'Create API Key';
            document.getElementById('modal-apikey-content').innerHTML = `
                <div class="form-group">
                    <label class="form-label">Label (optional)</label>
                    <input type="text" class="form-input" id="apikey-label" placeholder="My API Key">
                </div>
                <div class="form-group">
                    <label class="form-label" for="apikey-access">What is this key for?</label>
                    <select class="form-input" id="apikey-access">
                        <option value="shop">Connecting my shop</option>
                        <option value="payments">A donation or payment button on a web page</option>
                    </select>
                    <p style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 0.5rem;">
                        Anyone who visits a web page can read a key placed in it. A button key can only
                        ask for new payments. Never put a shop key in a web page.
                    </p>
                </div>
                <button class="btn btn-full" onclick="submitCreateApiKey('${storeId}')">Create Key</button>
                <button class="btn btn-secondary btn-full" style="margin-top: 0.5rem;" onclick="closeModal('modal-apikey')">Cancel</button>
            `;
            openModal('modal-apikey');
            document.getElementById('apikey-label').focus();
        }

        async function submitCreateApiKey(storeId) {
            const label = document.getElementById('apikey-label').value || 'API Key';

            const access = document.getElementById('apikey-access').value;

            const response = await postWithCsrf(adminUrl,
                `action=create_api_key&store_id=${storeId}&label=${encodeURIComponent(label)}&access=${access}`
            );

            const result = await response.json();

            if (response.ok) {
                showApiKeyResult(result.key, storeId);
            } else {
                showToast(result.error || 'Failed to create API key', 'error');
            }
        }

        function showApiKeyResult(key, storeId) {
            document.getElementById('modal-apikey-title').textContent = 'API Key Created';
            document.getElementById('modal-apikey-content').innerHTML = `
                <p style="color: var(--text-secondary); margin-bottom: 1rem;">Save this key now - it won't be shown again!</p>
                <div class="token-display" style="user-select: all; cursor: text;">${escapeHtml(key)}</div>
                <button class="btn btn-full" onclick="copyApiKey('${escapeHtml(key)}')">Copy to Clipboard</button>
                <button class="btn btn-secondary btn-full" style="margin-top: 0.5rem;" onclick="closeApiKeyModal('${escapeHtml(storeId)}')">Close</button>
            `;
        }

        function copyApiKey(key) {
            navigator.clipboard.writeText(key).then(() => {
                showToast('API key copied to clipboard', 'success');
            }).catch(() => {
                showToast('Failed to copy', 'error');
            });
        }

        function closeApiKeyModal(storeId) {
            closeModal('modal-apikey');
            // Refresh store details or store settings view
            if (document.getElementById('view-stores').classList.contains('active')) {
                loadStoreApiKeys();
            } else {
                const store = dashboardData?.stores?.find(s => s.id === storeId);
                if (store) showStoreDetails(storeId, store.name);
            }
        }

        async function deleteApiKey(keyId, storeId) {
            if (!confirm('Delete this API key?')) return;

            const response = await postWithCsrf(adminUrl, `action=delete_api_key&key_id=${encodeURIComponent(keyId)}`);
            if (!response.ok) {
                const result = await response.json().catch(() => ({}));
                showToast(result.error || 'Could not delete this API key', 'error');
            }

            const store = dashboardData?.stores?.find(s => s.id === storeId);
            if (store) showStoreDetails(storeId, store.name);
        }

        async function deleteApiKeyFromSettings(keyId) {
            if (!confirm('Delete this API key?')) return;

            const response = await postWithCsrf(adminUrl, `action=delete_api_key&key_id=${encodeURIComponent(keyId)}`);
            if (!response.ok) {
                const result = await response.json().catch(() => ({}));
                showToast(result.error || 'Could not delete this API key', 'error');
            }
            loadStoreApiKeys();
        }

        async function deleteStore(storeId, confirmFundLoss = false) {
            if (!confirmFundLoss && !confirm('Delete this store and all its data? This action cannot be undone.')) return;

            const params = `action=delete_store&store_id=${encodeURIComponent(storeId)}`
                + (confirmFundLoss ? '&confirm_fund_loss=1' : '');
            const response = await postWithCsrf(adminUrl, params);
            const result = await response.json().catch(() => ({}));

            // Server refuses to delete a funded store unless the operator confirms fund loss.
            if (response.status === 409 && result.error === 'store_has_balance') {
                const bal = result.balance;
                const more = (result.blockers || []).length
                    ? `\n\nIt also has:\n${result.blockers.map(b => `\u2022 ${b}`).join('\n')}` : '';
                if (confirm(`This store still holds ${bal} (mint units) of ecash.${more}\n\nDeleting it destroys the seed phrase and those funds are lost forever.\n\nOnly continue if you have backed up the seed phrase. Delete anyway?`)) {
                    return deleteStore(storeId, true);
                }
                return;
            }

            // Zero balance is not the same as nothing outstanding.
            if (response.status === 409 && result.error === 'store_has_unresolved_state') {
                const list = (result.blockers || []).map(b => `\u2022 ${b}`).join('\n');
                if (confirm(`This store has unresolved work:\n\n${list}\n\nDeleting it discards all of it, including any payment that arrives later. Delete anyway?`)) {
                    return deleteStore(storeId, true);
                }
                return;
            }

            if (!response.ok) {
                showToast(result.message || result.error || 'Failed to delete store', 'error');
                return;
            }

            closeModal('modal-store');
            // Clear current store selection
            currentStoreId = null;
            localStorage.removeItem('selectedStoreId');
            // Reload dashboard which will auto-select first store
            loadDashboard();
            // If on store settings view, reload it
            if (document.getElementById('view-stores').classList.contains('active')) {
                loadStoreSettings();
            }
        }

        // ---- Stranded-fund recovery (funds left behind by a past mint change) ----

        async function scanStrandedFunds() {
            const box = document.getElementById('stranded-results');
            box.innerHTML = '<div class="loading"><div class="spinner"></div></div>';
            try {
                const response = await postWithCsrf(adminUrl, 'action=scan_stranded_funds');
                const result = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(result.error || 'Scan failed');
                renderStrandedResults(result.stranded || []);
            } catch (e) {
                box.innerHTML = '';
                showToast(e.message || 'Scan failed', 'error');
            }
        }

        function renderStrandedResults(list) {
            const box = document.getElementById('stranded-results');
            if (!list.length) {
                box.innerHTML = '<p class="form-help" style="margin: 0;">No stranded funds found. ✅</p>';
                return;
            }
            box.innerHTML = list.map((s, i) => {
                const mint = s.mint_url ? escapeHtml(s.mint_url) : '<em>unknown mint</em>';
                const unit = (s.unit || '').toUpperCase();
                const amt = s.unit ? `${s.amount} ${unit}` : `${s.amount} units`;
                const ks = (s.keysets || []).map(escapeHtml).join(', ');
                const canExport = !!s.mint_url && s.exportable !== false;
                const note = s.note ? `<div class="form-help" style="margin: 0;">${escapeHtml(s.note)}</div>` : '';
                return `
                    <div class="store-info-item" style="flex-direction: column; align-items: stretch; gap: 0.4rem; border: 1px solid var(--border, rgba(255,255,255,0.1)); border-radius: 8px; padding: 0.75rem; margin-bottom: 0.5rem;">
                        <div><strong>${amt}</strong> &middot; ${mint}</div>
                        <div style="font-size: 0.75rem; color: var(--text-secondary); word-break: break-all;">
                            ${escapeHtml(s.count)} piece(s) of ecash &middot; key set: ${escapeHtml(ks || '-')}
                        </div>
                        ${note}
                        ${canExport
                            ? `<button class="btn btn-secondary" data-stranded="${i}" style="align-self: flex-start; padding: 0.3rem 0.7rem; font-size: 0.8rem;">Export as token</button>`
                            : (s.mint_url ? '' : `<div class="form-help" style="margin: 0;">Mint not in history — use "Recover from a mint I know" below with the old mint URL.</div>`)}
                        <div class="stranded-token" id="stranded-token-${i}" style="display: none;"></div>
                    </div>`;
            }).join('');
            list.forEach((s, i) => {
                const btn = box.querySelector(`[data-stranded="${i}"]`);
                if (btn) btn.addEventListener('click', () => exportStrandedFunds(s, i));
            });
        }

        async function exportStrandedFunds(entry, index) {
            try {
                let params = `action=export_stranded_funds&mint_url=${encodeURIComponent(entry.mint_url)}&unit=${encodeURIComponent(entry.unit || 'sat')}`;
                if (Object.prototype.hasOwnProperty.call(entry, 'account')) {
                    params += `&account=${encodeURIComponent(entry.account == null ? '' : entry.account)}`;
                }
                const response = await postWithCsrf(adminUrl, params);
                const result = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(result.error || 'Export failed');

                const target = index !== null ? document.getElementById(`stranded-token-${index}`) : document.getElementById('stranded-results');
                const unit = escapeHtml((result.unit || '').toUpperCase());
                target.style.display = 'block';
                target.innerHTML = `
                    <div style="margin-top: 0.5rem; padding: 0.75rem; background: rgba(247,147,26,0.1); border-radius: 8px;">
                        <div style="font-size: 0.85rem; margin-bottom: 0.5rem;">Claimable token for <strong>${escapeHtml(result.amount)} ${unit}</strong> — redeem it in any Cashu wallet on <code>${escapeHtml(result.mint_url)}</code>:</div>
                        <textarea readonly style="width: 100%; min-height: 70px; font-size: 0.7rem; word-break: break-all;">${escapeHtml(result.token)}</textarea>
                        <div style="display: flex; gap: 0.5rem; margin-top: 0.5rem; flex-wrap: wrap;">
                            <button class="btn btn-secondary" id="copy-stranded-${index}" style="padding: 0.3rem 0.7rem; font-size: 0.8rem;">Copy</button>
                            <button class="btn btn-danger" id="recovered-stranded-${index}" style="padding: 0.3rem 0.7rem; font-size: 0.8rem;">I've claimed it — mark recovered</button>
                        </div>
                        <p class="form-help" style="margin: 0.5rem 0 0;">This money is now marked as exported, so it no longer counts in your balance. If you lose the token, open this screen again to see the same one; marking it recovered writes it off.</p>
                    </div>`;
                const copyBtn = document.getElementById(`copy-stranded-${index}`);
                if (copyBtn) copyBtn.addEventListener('click', () => {
                    navigator.clipboard.writeText(result.token).then(() => showToast('Token copied', 'success'));
                });
                const recBtn = document.getElementById(`recovered-stranded-${index}`);
                if (recBtn) recBtn.addEventListener('click', () => markStrandedRecovered(result, index));
            } catch (e) {
                showToast(e.message || 'Export failed', 'error');
            }
        }

        async function markStrandedRecovered(entry, index, unverified = false) {
            if (!unverified && !confirm('Mark these funds as recovered? Only do this after you have successfully claimed the token.')) return;
            try {
                let params = `action=mark_stranded_recovered&mint_url=${encodeURIComponent(entry.mint_url)}&unit=${encodeURIComponent(entry.unit || 'sat')}`;
                params += `&account=${encodeURIComponent(entry.account == null ? '' : entry.account)}`;
                params += `&export_id=${encodeURIComponent(entry.export_id || '')}`;
                if (unverified) params += '&confirm_unverified=1';
                const response = await postWithCsrf(adminUrl, params);
                const result = await response.json().catch(() => ({}));
                // The mint could not confirm the claim: a second, differently worded
                // question, so a write-off of unclaimed money is never one click.
                if (response.status === 409 && result.error === 'mint_unreachable' && !unverified) {
                    if (confirm(result.message + '\n\nDoes your wallet show this money arrived? Press OK only if it does.')) {
                        return markStrandedRecovered(entry, index, true);
                    }
                    return;
                }
                if (!response.ok) throw new Error(result.message || result.error || 'Failed');
                showToast('Marked as recovered', 'success');
                scanStrandedFunds();
            } catch (e) {
                showToast(e.message || 'Failed', 'error');
            }
        }

        async function saveMintChange(confirmStranding) {
            if (!currentStoreId) return;
            const mintUrl = document.getElementById('edit-mint-url').value.trim();
            const mintUnit = (document.getElementById('edit-mint-unit').value.trim() || 'sat').toLowerCase();
            if (!mintUrl) { showToast('Enter a mint URL', 'error'); return; }
            try {
                let params = `action=update_store&store_id=${encodeURIComponent(currentStoreId)}`
                    + `&mint_url=${encodeURIComponent(mintUrl)}&mint_unit=${encodeURIComponent(mintUnit)}`;
                if (confirmStranding) params += '&confirm_stranding=1';
                const response = await postWithCsrf(adminUrl, params);
                const result = await response.json().catch(() => ({}));

                // Work in progress is a hard stop, not a choice: the operator cannot
                // weigh "an in-flight withdrawal" against changing mints, and there is
                // no safe way to proceed while it is unresolved.
                if (response.status === 409 && result.error === 'mint_change_blocked') {
                    const list = (result.blockers || []).map(b => `\u2022 ${b}`).join('\n');
                    alert('Cannot change the mint yet\n\n'
                        + 'This store still has payments or transfers in progress:\n\n'
                        + list
                        + '\n\nSwitching mints now would leave them with nowhere to go. '
                        + 'Wait until they finish, then try again.');
                    return;
                }

                if (response.status === 409 && result.error === 'mint_change_strands_funds') {
                    // Big warning + offer to export first; proceed only if confirmed.
                    if (confirmMintChangeStranding(result)) {
                        return saveMintChange(true);
                    }
                    showToast('Mint change cancelled — export your balance first, then retry.', '');
                    return;
                }
                if (!response.ok) {
                    showToast(result.error || 'Failed to change mint', 'error');
                    return;
                }
                if (result.warning) {
                    // Saved, but not usable yet — that is not a success message.
                    alert('Mint changed\n\n' + result.warning);
                } else {
                    showToast('Mint updated. Any old balance is recoverable below.', 'success');
                }
                document.getElementById('mint-change-editor').style.display = 'none';
                loadStoreSettings();
                if (typeof loadDashboard === 'function') loadDashboard();
                scanStrandedFunds();
            } catch (e) {
                showToast(e.message || 'Failed to change mint', 'error');
            }
        }

        // Big warning shown by the store-save flow when changing a store's mint/unit
        // would strand its balance (server returns 409 mint_change_strands_funds).
        // Returns true if the operator chose to proceed anyway.
        function confirmMintChangeStranding(result) {
            const unit = (result.currentUnit || 'sat').toUpperCase();
            const bal = result.balanceUnknown
                ? 'an unknown amount of ecash (the current mint could not be reached to verify)'
                : `${result.balance} ${unit} of ecash`;
            return confirm(
                '⚠️ WARNING: this store currently holds ' + bal + '.\n\n' +
                'Changing its mint or unit will make that balance INVISIBLE and UNSPENDABLE through this store — ' +
                'the funds stay at the old mint (' + (result.currentMint || 'current mint') + ').\n\n' +
                'Recommended: cancel, export/withdraw the balance first, then change the mint.\n' +
                'The funds remain recoverable afterwards under "Recover funds from a previous mint", but only if ' +
                'the old mint stays online and you keep the seed phrase.\n\n' +
                'Change the mint anyway?'
            );
        }

        // Export Max button - uses pre-loaded dashboard data for instant response
        function sendMax() {
            const mintUnit = dashboardData?.mintUnit || 'sat';
            const exportAvailable = dashboardData?.exportAvailable || 0;

            if (exportAvailable > 0) {
                const donate = document.getElementById('export-donate').checked;

                let maxAmountSmallest = exportAvailable;

                // Account for donation percentage (donation is on top of amount)
                if (donate) {
                    maxAmountSmallest = Math.floor(maxAmountSmallest / (1 + DONATION_PERCENT / 100));
                }

                // Convert to display format (divide by 100 for fiat)
                const displayValue = toInputValue(Math.max(0, maxAmountSmallest), mintUnit);
                document.getElementById('export-amount').value = displayValue;
                updateExportDonation();  // Update donation display
            } else {
                showToast('No balance available to send', 'error');
            }
        }

        // Modals
        function openModal(id) {
            // Configure input attributes based on mint unit
            const mintUnit = dashboardData?.mintUnit || 'sat';
            const isFiat = isFiatUnit(mintUnit);

            // Reset export modal state
            if (id === 'modal-export') {
                // Stop any active claim checking
                if (exportCheckInterval) {
                    clearInterval(exportCheckInterval);
                    exportCheckInterval = null;
                }
                exportSecrets = null;

                // Remove any existing success overlay
                const modal = document.getElementById('modal-export');
                const modalContent = modal.querySelector('.modal');
                const existingOverlay = Array.from(modalContent.children).find(el =>
                    el.style.position === 'absolute' && el.style.zIndex === '1000'
                );
                if (existingOverlay) {
                    existingOverlay.remove();
                }

                document.getElementById('export-form').style.display = 'block';
                document.getElementById('export-result').style.display = 'none';
                document.getElementById('export-amount').value = '';
                document.getElementById('export-qr').innerHTML = '';
                document.getElementById('export-donate').checked = true;
                document.getElementById('export-donate-amount').textContent = '0';

                // Set input attributes for fiat vs sats
                const exportInput = document.getElementById('export-amount');
                exportInput.step = inputStep(mintUnit);
                exportInput.min = inputStep(mintUnit);
                exportInput.placeholder = isFiat ? '0.00' : '0';

                // Reset export button state
                const exportBtn = document.getElementById('btn-confirm-export');
                exportBtn.textContent = 'Generate Token';
                exportBtn.disabled = true; // Will be enabled by updateExportDonation() when amount entered
            }
            if (id === 'modal-withdraw') {
                document.getElementById('withdraw-address').value = '';
                document.getElementById('withdraw-amount').value = '';
                document.getElementById('withdraw-amount').disabled = false;
                document.getElementById('btn-withdraw-max').disabled = false;
                document.getElementById('withdraw-donate').checked = true;
                document.getElementById('donate-amount').textContent = '0';
                document.getElementById('withdraw-destination-help').textContent = 'Lightning address or BOLT-11 invoice';
                document.getElementById('withdraw-destination-help').style.color = 'var(--text-secondary)';
                document.getElementById('withdraw-max-with-donation').textContent = '';
                document.getElementById('withdraw-amount-fiat-equiv').style.display = 'none';
                bolt11FixedAmount = null;
                bolt11FeeEstimate = null;
                bolt11MeltError = false;

                // Reset withdraw button state
                const withdrawBtn = document.getElementById('btn-confirm-withdraw');
                withdrawBtn.textContent = 'Withdraw';
                withdrawBtn.disabled = true; // Will be enabled by updateWithdrawInfo() when valid input

                // Lightning withdrawals ALWAYS use SAT (Lightning Network operates in satoshis)
                const withdrawInput = document.getElementById('withdraw-amount');
                withdrawInput.step = '1';
                withdrawInput.min = '1';
                withdrawInput.placeholder = '0';

                // Set label to SAT
                const amountLabel = document.querySelector('#withdraw-amount-group .form-label');
                if (amountLabel) {
                    amountLabel.innerHTML = 'Amount (<span class="unit-label">SAT</span>)';
                }

                // For fiat mints, show fiat balance primary with SAT approximation
                // The fiat amount is what they actually have; SAT is an estimate based on our exchange rate.
                // One withdrawal pays from one mint, so show that mint's balance (exportAvailable),
                // not the total across mints, which a single withdrawal cannot reach.
                if (isFiat) {
                    const balanceFiat = dashboardData?.exportAvailable ?? 0;
                    const total = dashboardData?.balance || 0;
                    const balanceSats = total > 0
                        ? Math.floor((dashboardData?.balanceInSats || 0) * balanceFiat / total)
                        : 0;
                    document.getElementById('withdraw-available').textContent =
                        `${formatAmount(balanceFiat, mintUnit)} ${mintUnit.toUpperCase()} (~${balanceSats.toLocaleString()} SAT)`;
                } else {
                    document.getElementById('withdraw-available').textContent =
                        `${formatAmount(dashboardData?.exportAvailable ?? 0, mintUnit)} ${mintUnit.toUpperCase()}`;
                }

                updateWithdrawInfo();
            }
            if (id === 'modal-request') {
                // Check that a store is selected
                if (!currentStoreId) {
                    showToast('Please select a store first', 'error');
                    return;
                }

                document.getElementById('request-amount').value = '';
                document.getElementById('request-memo').value = '';

                // The store's unit, or its display currency when it has one.
                const store = dashboardData?.stores?.find(s => s.id === currentStoreId);
                const mintUnit = store?.mint_unit || 'sat';
                updateAmountInputForStore(mintUnit, store?.display_currency || null);
            }

            document.getElementById(id).classList.add('visible');
        }

        function closeModal(id) {
            document.getElementById(id).classList.remove('visible');

            if (id === 'modal-token-view' && activeAnimatedQr) {
                activeAnimatedQr.destroy();
                activeAnimatedQr = null;
            }

            // Cleanup and refresh when closing export modal
            if (id === 'modal-export') {
                // Stop claim checking
                if (exportCheckInterval) {
                    clearInterval(exportCheckInterval);
                    exportCheckInterval = null;
                }
                if (activeAnimatedQr) {
                    activeAnimatedQr.destroy();
                    activeAnimatedQr = null;
                }
                exportSecrets = null;

                loadDashboard();
            }
        }

        // Check if exported token has been claimed
        async function checkIfTokenClaimed() {
            if (!exportSecrets || exportSecrets.length === 0) return;
            if (!currentStoreId) return;

            try {
                const secretsJson = JSON.stringify(exportSecrets);
                const response = await postWithCsrf(adminUrl,
                    `action=check_proofs_spent&store_id=${encodeURIComponent(currentStoreId)}&secrets=${encodeURIComponent(secretsJson)}`
                );

                const result = await response.json();

                if (result.spent) {
                    // Token has been claimed!
                    showTokenClaimedSuccess();
                }
            } catch (e) {
                console.error('Failed to check if token claimed:', e);
            }
        }

        // Show success when token is claimed
        function showTokenClaimedSuccess() {
            // Stop checking
            if (exportCheckInterval) {
                clearInterval(exportCheckInterval);
                exportCheckInterval = null;
            }

            // Get export modal
            const modal = document.getElementById('modal-export');
            const modalContent = modal.querySelector('.modal');

            // Create success overlay
            const successOverlay = document.createElement('div');
            successOverlay.style.cssText = `
                position: absolute;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background: rgba(76, 175, 80, 0.95);
                border-radius: 24px;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                z-index: 1000;
                cursor: pointer;
                animation: fadeIn 0.3s ease;
            `;

            successOverlay.innerHTML = `
                <div style="font-size: 4rem; margin-bottom: 1rem;">🎉</div>
                <div style="font-size: 1.5rem; font-weight: 600; color: white; margin-bottom: 0.5rem;">Token Claimed!</div>
                <div style="font-size: 0.9rem; color: rgba(255,255,255,0.9);">Recipient received the funds</div>
                <div style="font-size: 0.85rem; color: rgba(255,255,255,0.7); margin-top: 2rem;">Click anywhere to close</div>
            `;

            // Add fadeIn animation
            const style = document.createElement('style');
            style.textContent = '@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }';
            document.head.appendChild(style);

            // Click to close
            successOverlay.addEventListener('click', () => {
                closeModal('modal-export');
            });

            modalContent.style.position = 'relative';
            modalContent.appendChild(successOverlay);

            // Update balance
            loadDashboard();
        }

        // Utility: escape HTML
        function escapeHtml(text) {
            // Encode quotes too, so values are safe inside single/double-quoted HTML
            // attributes (e.g. onclick='fn("...")'), not just text nodes.
            // See FABLE-SECURITY-AUDIT (HIGH-3).
            return String(text ?? '').replace(/[&<>"']/g, function (c) {
                return {
                    '&': '&amp;', '<': '&lt;', '>': '&gt;',
                    '"': '&quot;', "'": '&#39;'
                }[c];
            });
        }

        // Toast
        function showToast(message, type = '') {
            const toast = document.getElementById('toast');
            toast.textContent = message;
            toast.className = `toast show ${type}`;
            setTimeout(() => toast.classList.remove('show'), 3000);
        }
    </script>
</body>
</html>
