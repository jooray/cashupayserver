<?php
/**
 * A mint whose largest denomination (2048) is smaller than the amount.
 *
 * The wallet used to ask for a 4096 output, which the mint has no key for, so a paid
 * 5430 sat invoice stayed "Processing" for ever. New ones settle, and ones already stuck
 * settle on the first background run after the upgrade.
 *
 * Uses a local mock mint (tests/mock_mint_router.php); no network, no real funds.
 *
 * Run: php tests/keyset_denominations.php
 */

declare(strict_types=1);

require_once __DIR__ . '/support/processes.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script runs from the command line only.');
}

$root = dirname(__DIR__);
$dataDir = sys_get_temp_dir() . '/cashupay-denominations-' . bin2hex(random_bytes(8));
mkdir($dataDir, 0700, true);
define('CASHUPAY_DATA_DIR', $dataDir);

require_once $root . '/cashu-wallet-php/CashuWallet.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/invoice.php';

function check(bool $cond, string $what): void {
    if (!$cond) { fwrite(STDERR, "FAIL: $what\n"); exit(1); }
    echo "  ok: $what\n";
}

$mintProc = null;
$port = testFreePort();
$mintProc = proc_open(
    ['php', '-S', "127.0.0.1:$port", "$root/tests/mock_mint_router.php"],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes, $root, ['MOCK_MINT_STATE' => "$dataDir/mint.json"] + getenv()
);
$mint = "http://127.0.0.1:$port";
for ($i = 0; $i < 50 && !@file_get_contents("$mint/v1/info"); $i++) {
    usleep(100000);
}
register_shutdown_function(function () use ($dataDir, &$mintProc) {
    if ($mintProc) { testStopProcess($mintProc); }
    exec('rm -rf ' . escapeshellarg($dataDir));
});

function pay(string $mintUrl, string $quoteId): void {
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => 'Content-Type: application/json',
        'content' => json_encode(['quote' => $quoteId]),
    ]]);
    @file_get_contents("$mintUrl/__control/pay", false, $ctx);
}

Database::initialize();
Config::set('setup_complete', '1');
// The mock mint listens on 127.0.0.1; the connect guard refuses that unless allowed.
Config::set('allow_private_mints', true);
Database::insert('stores', [
    'id' => 's1', 'name' => 's1', 'wallet_account_id' => Database::generateWalletAccountId(),
    'mint_url' => $mint, 'mint_unit' => 'sat',
    'seed_phrase' => 'half depart obvious quality work element tank gorilla view sugar picture humble',
    'exchange_fee_percent' => 0, 'created_at' => Database::timestamp(),
]);
Invoice::initializeWalletForStore('s1', false);

use Cashu\ProofState;
use Cashu\Wallet;

function polls(string $id): string {
    // As if the last poll and mint attempt were long ago.
    Database::update('invoices', ['last_polled_at' => null, 'processing_since' => time() - 3600], 'id = ?', [$id]);
    Invoice::pollPendingQuotes();
    return Invoice::getById($id)['status'];
}

echo "An invoice larger than the biggest denomination settles\n";
$inv = Invoice::create('s1', ['amount' => 5430, 'currency' => 'sat']);
pay($mint, $inv['quote_id']);
check(polls($inv['id']) === 'Settled', 'a paid 5430 sat invoice settles');
$wallet = Invoice::getWalletForStore('s1');
$storage = $wallet->getStorage();
$proofs = $storage->getProofsAsObjects(ProofState::UNSPENT);
$amounts = array_map(fn($p) => $p->amount, $proofs);
sort($amounts);
check($amounts === [2, 4, 16, 32, 256, 1024, 2048, 2048], '2048 is used twice');

echo "An invoice already stuck by an older version settles too\n";
foreach (['poll' => 0, 'background recovery' => 3] as $by => $replans) {
    $stuck = Invoice::create('s1', ['amount' => 5430, 'currency' => 'sat']);
    pay($mint, $stuck['quote_id']);
    // The journal older versions left: powers of two, replaced up to MAX_MINT_REPLANS times.
    $old = Wallet::splitAmount(5430);
    $plan = $storage->preparePendingSpend('mint:' . $stuck['quote_id'], 'mint', [], $wallet->getActiveKeysetId(), $old);
    for ($i = 0; $i < $replans; $i++) {
        $plan = $storage->replacePendingMintPlan($stuck['quote_id'], $plan, $wallet->getActiveKeysetId(), $old);
    }
    Database::update('invoices', ['status' => 'Processing', 'created_at' => time() - 86400 * 20,
        'expiration_time' => time() - 86400 * 19], 'id = ?', [$stuck['id']]);
    $before = Invoice::getBalance('s1');
    if ($by === 'background recovery') {
        $result = Invoice::recoverPendingWalletOperations();
        check($result['mints'] === 1 && $result['errors'] === [], 'background recovery mints it');
    }
    check(polls($stuck['id']) === 'Settled', "it settles ($by)");
    check(Invoice::getBalance('s1') === $before + 5430, 'and the money is in the balance once');
    check($storage->getPendingOperations() === [], 'nothing is left unfinished');
}

echo "A token handed out and taken back is swapped into offered denominations\n";
$token = array_slice($storage->getProofsAsObjects(ProofState::UNSPENT), 0, 40);
$secrets = array_map(fn($p) => $p->secret, $token);
$value = Wallet::sumProofs($token);
check($value > 4096, 'the token is worth more than the biggest denomination');
Invoice::markProofsExported('s1', $secrets);
check(Invoice::reclaimExportedProofs('s1', $secrets) === $value - $wallet->calculateFee($token), 'it is taken back for its value less the fee');

echo "keyset_denominations: OK\n";
