<?php
/**
 * Mints that must not take new payments: a test mint (NUT-06 `demo: true`, its ecash is
 * not real money) and a mint that offers the store's unit only on keysets v3 (NUT-02
 * version byte 02, BLS12-381), which the wallet library does not support.
 *
 *  - Both are refused at configuration time (MintHelpers::assertMintUsable, the setup
 *    wizard's expiry test), in the operator's words.
 *  - A mint that turns demo on after it was configured gets no new invoice (it fails
 *    over to a backup mint). The dashboard keeps a notice that it is being skipped, even
 *    though the backup took the payment, until that mint takes payments again or the
 *    operator dismisses it. Money already held at a test mint stays in the balance and
 *    can still be withdrawn over Lightning.
 *  - When the main mint is merely down and the backup is refused, the main mint's real
 *    error is the cause, and the refusal is reported against the backup's address.
 *  - The demo refusal can be switched off for development (allow_demo_mints).
 *  - A v3 keyset beside a pre-v3 one does not get in the way: payments still settle.
 *  - Money held at a mint that moves to keysets v3 only cannot be withdrawn over
 *    Lightning; it stays in the wallet, and after the store switches to another mint it
 *    can be exported as a Cashu token through "Recover funds from a previous mint".
 *  - The public receive endpoint refuses new ecash payments to such a mint, and ecash on
 *    a v3 keyset, and releases the request for a real payment.
 *
 * Uses local mock mints (tests/mock_mint_router.php); no network, no real funds.
 *
 * Run: php tests/mint_usability_2026_12.php
 */

declare(strict_types=1);

require_once __DIR__ . '/support/processes.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script runs from the command line only.');
}

$root = dirname(__DIR__);
$dataDir = sys_get_temp_dir() . '/cashupay-mintuse-' . bin2hex(random_bytes(8));
mkdir($dataDir, 0700, true);
define('CASHUPAY_DATA_DIR', $dataDir);

require_once $root . '/cashu-wallet-php/CashuWallet.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/invoice.php';
require_once $root . '/includes/mint_helpers.php';
require_once $root . '/includes/lightning_address.php';
require_once $root . '/includes/payment_request.php';

function check(bool $cond, string $what): void {
    if (!$cond) { fwrite(STDERR, "FAIL: $what\n"); exit(1); }
    echo "  ok: $what\n";
}

$procs = [];
register_shutdown_function(function () use ($dataDir) {
    global $procs;
    foreach ($procs as $p) { testStopProcess($p); }
    exec('rm -rf ' . escapeshellarg($dataDir));
});

function startServer(array $cmd, array $env): int {
    global $procs, $root;
    $port = testFreePort();
    $cmd = str_replace('{port}', (string)$port, $cmd);
    $procs[] = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes, $root, $env + getenv());
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
    return $port;
}

function startMint(string $name): string {
    global $root, $dataDir;
    $port = startServer(['php', '-S', '127.0.0.1:{port}', "$root/tests/mock_mint_router.php"],
        ['MOCK_MINT_STATE' => "$dataDir/$name.json"]);
    $url = "http://127.0.0.1:$port";
    for ($i = 0; $i < 50 && !@file_get_contents("$url/v1/info"); $i++) { usleep(100000); }
    return $url;
}

/** @return array{0:int,1:string} */
function http(string $method, string $url, ?string $body = null): array {
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'ignore_errors' => true, 'timeout' => 20,
        'header' => "Content-Type: application/json\r\n", 'content' => $body ?? '',
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) { $code = (int)$m[1]; }
    }
    return [$code, (string)$resp];
}

function control(string $mintUrl, string $what, array $body = []): void {
    http('POST', "$mintUrl/__control/$what", json_encode($body ?: new stdClass()));
}

function freshRequest(): void {
    (new ReflectionProperty(Invoice::class, 'walletCache'))->setValue(null, []);
}

function quoteCount(string $name): int {
    global $dataDir;
    $state = json_decode((string)file_get_contents("$dataDir/$name.json"), true);
    return count($state['quotes'] ?? []);
}

function usabilityError(string $mintUrl, string $unit = 'sat'): ?MintUnusableException {
    try {
        MintHelpers::assertMintUsable($mintUrl, $unit);
        return null;
    } catch (MintUnusableException $e) {
        return $e;
    }
}

function payAndPoll(string $mintUrl, array $invoice): string {
    control($mintUrl, 'pay', ['quote' => $invoice['quote_id']]);
    Database::update('invoices', ['last_polled_at' => null], 'id = ?', [$invoice['id']]);
    Invoice::pollSingleQuote($invoice['id'], true);
    return (string)Database::fetchOne('SELECT status FROM invoices WHERE id = ?', [$invoice['id']])['status'];
}

$main = startMint('main');       // the store's mint; turns demo on later
$backup = startMint('backup');   // a v3 keyset beside its v2 one
$v3only = startMint('v3only');   // only keysets v3 active
$demo = startMint('demo');       // a test mint from the start

Database::initialize();
Config::set('setup_complete', true);
// The mock mints listen on 127.0.0.1; the connect guard refuses that unless allowed.
Config::set('allow_private_mints', true);

control($backup, 'v3');
control($v3only, 'v3', ['only' => true]);
control($demo, 'demo', ['enabled' => true]);

echo "Configuration time: unusable mints are refused in plain words\n";
check(usabilityError($main) === null, 'an ordinary mint is accepted');
check(usabilityError($backup) === null, 'a mint with a v3 keyset beside a pre-v3 one is accepted');
$e = usabilityError($demo);
check($e !== null && $e->getReason() === MintUnusableException::DEMO
    && $e->getMessage() === MintHelpers::DEMO_MINT_MESSAGE, 'a test mint is refused: its money is not real');
$e = usabilityError($v3only);
check($e !== null && $e->getReason() === MintUnusableException::KEYSET_V3
    && str_contains($e->getMessage(), 'newer key type (keysets v3) that CashuPayServer does not support yet'),
    'a keysets-v3-only mint is refused with the keysets v3 explanation');
$units = \Cashu\Wallet::getSupportedUnits($v3only);
check(MintHelpers::unitIsV3Only($units['sat']), 'the setup wizard sees its unit as v3-only');
check(!MintHelpers::unitIsV3Only(\Cashu\Wallet::getSupportedUnits($backup)['sat']), 'but not the mixed mint\'s');
$before = quoteCount('v3only');
$expiry = MintHelpers::testExpiry($v3only, 'sat');
check($expiry['success'] === false && ($expiry['reason'] ?? null) === 'keyset_v3'
    && $expiry['error'] === MintHelpers::KEYSET_V3_MESSAGE, 'the setup wizard\'s mint test says why');
check(quoteCount('v3only') === $before, 'without asking that mint for an invoice');
$expiry = MintHelpers::testExpiry($demo, 'sat');
check($expiry['success'] === false && ($expiry['reason'] ?? null) === 'demo', 'the same for a test mint');
$threw = false;
try {
    MintHelpers::assertInfoNotDemo((new \Cashu\MintClient($demo))->get('info'));
} catch (MintUnusableException $e) {
    $threw = true;
}
check($threw, 'the unit-less setup step reads the demo flag from the mint info');

echo "Development: test mints can be allowed on purpose (off by default)\n";
check(!MintHelpers::demoMintsAllowed(), 'off by default');
Config::set('allow_demo_mints', true);
check(usabilityError($demo) === null, 'allow_demo_mints accepts a test mint');
check(usabilityError($v3only) !== null, 'but never a keysets-v3-only mint');
Config::delete('allow_demo_mints');

echo "A store's mint that turns into a test mint later\n";
$storeId = 'store_m';
Database::insert('stores', [
    'id' => $storeId, 'name' => 'Main shop', 'wallet_account_id' => Database::generateWalletAccountId(),
    'mint_url' => $main, 'mint_unit' => 'sat',
    'seed_phrase' => 'half depart obvious quality work element tank gorilla view sugar picture humble',
    'exchange_fee_percent' => 0, 'created_at' => Database::timestamp(),
]);
Invoice::initializeWalletForStore($storeId, false);
$invoice = Invoice::create($storeId, ['amount' => 500, 'currency' => 'sat']);
check(payAndPoll($main, $invoice) === 'Settled' && Invoice::getBalance($storeId) === 500, 'the store holds 500 sat at its mint');

control($main, 'demo', ['enabled' => true]);
freshRequest();
$before = quoteCount('main');
$failure = null;
try {
    Invoice::create($storeId, ['amount' => 21, 'currency' => 'sat']);
} catch (Throwable $e) {
    $failure = $e;
}
check($failure !== null && quoteCount('main') === $before, 'no new invoice is issued against it');
check($failure !== null && $failure->getPrevious() instanceof MintUnusableException, 'the cause is kept');
$public = Invoice::recordCheckoutFailure($storeId, $failure);
check(Config::get('checkout_failures_' . $storeId)['reason'] === 'demo', 'the dashboard records that the mint turned into a test mint');
check($public === Invoice::CHECKOUT_UNAVAILABLE_MESSAGE, 'the shop gets the usual "pay another way" answer');

freshRequest();
check(Invoice::getBalance($storeId) === 500, 'the money already held there is still shown');
$withdrawal = LightningAddress::meltToBolt11($storeId, 'lnbc200n1lnbcmockmelt20');
check(($withdrawal['success'] ?? false) === true && Invoice::getBalance($storeId) < 500, 'and can still be withdrawn');

echo "A backup mint takes over, and a v3 keyset beside its v2 one does not get in the way\n";
Config::addStoreBackupMint($storeId, $backup, 'sat', 10);
$recovery = Invoice::advanceStoreRecovery($storeId, 20.0, $backup, 'sat');
check($recovery['error'] === null && $recovery['ready'], 'the backup mint is ready');
freshRequest();
$invoice = Invoice::create($storeId, ['amount' => 21, 'currency' => 'sat']);
check($invoice['mint_url'] === $backup, 'the invoice is issued at the backup mint');
check(payAndPoll($backup, $invoice) === 'Settled', 'and settles on its pre-v3 keyset');
Invoice::recordCheckoutSuccess($storeId);
$notices = Invoice::skippedMintNotices($storeId);
check(count($notices) === 1 && $notices[0]['mint'] === $main && $notices[0]['primary'] === true
    && $notices[0]['reason'] === 'demo' && $notices[0]['via'] === $backup,
    'the dashboard keeps saying the main mint is skipped and payments go to the backup, after a successful checkout');
check(Config::get('checkout_failures_' . $storeId) === null, '(the checkout-failure note itself is gone)');
check(Invoice::dismissSkippedMints($storeId) && Invoice::skippedMintNotices($storeId) === [], '"Got it" hides it');
freshRequest();
Invoice::create($storeId, ['amount' => 21, 'currency' => 'sat']);
check(Invoice::skippedMintNotices($storeId) === [], 'and it stays hidden while the reason is the same');

echo "With test mints allowed, the main mint is used again\n";
Config::set('allow_demo_mints', true);
freshRequest();
check(Invoice::create($storeId, ['amount' => 21, 'currency' => 'sat'])['mint_url'] === $main, 'allow_demo_mints lifts the refusal');
check(!is_array(Config::get('skipped_mints_' . $storeId)) || !isset(Config::get('skipped_mints_' . $storeId)[$main]),
    'a mint that takes a payment again is no longer listed as skipped');
Config::delete('allow_demo_mints');

echo "Main mint down, backup refused: each mint gets its own diagnosis\n";
$downStore = 'store_d';
$downUrl = 'http://127.0.0.1:' . testFreePort(); // nothing listens there
Database::insert('stores', [
    'id' => $downStore, 'name' => 'Down shop', 'wallet_account_id' => Database::generateWalletAccountId(),
    'mint_url' => $downUrl, 'mint_unit' => 'sat',
    'seed_phrase' => 'letter advice cage absurd amount doctor acoustic avoid letter advice cage above',
    'exchange_fee_percent' => 0, 'created_at' => Database::timestamp(),
]);
Config::addStoreBackupMint($downStore, $demo, 'sat', 10);
$recovery = Invoice::advanceStoreRecovery($downStore, 20.0, $demo, 'sat');
check($recovery['error'] === null && $recovery['ready'], 'the test-mint backup is set up (bypassing the admin check)');
freshRequest();
$failure = null;
try {
    Invoice::create($downStore, ['amount' => 21, 'currency' => 'sat']);
} catch (Throwable $e) {
    $failure = $e;
}
check($failure instanceof MintQuoteFailedException && !($failure->getPrevious() instanceof MintUnusableException)
    && $failure->getMintUrl() === $downUrl, 'the cause is the main mint\'s own error, with its address');
Invoice::recordCheckoutFailure($downStore, $failure);
$record = Config::get('checkout_failures_' . $downStore);
check($record['reason'] === 'mint' && $record['mint_url'] === $downUrl, 'the dashboard says the main mint did not answer');
$notices = Invoice::skippedMintNotices($downStore);
check(count($notices) === 1 && $notices[0]['mint'] === $demo && $notices[0]['primary'] === false
    && $notices[0]['reason'] === 'demo' && $notices[0]['via'] === null,
    'and names the backup, by its own address, as the test mint being skipped');
require_once $root . '/includes/alerts.php';
Invoice::recordCheckoutFailure($downStore, $failure); // alerts start at the second failure
$alertText = '';
foreach (Alerts::problems() as $problem) {
    $alertText .= $problem['text'] . "\n";
}
check(str_contains($alertText, "($downUrl) is not answering") && !str_contains($alertText, "($downUrl) says it is a test"),
    'the alert blames the main mint only for not answering');
check(str_contains($alertText, "backup mint $demo of \"Down shop\" is being skipped because it says it is a test service"),
    'and names the backup as the test mint');
// The dashboard and alerts read records without mint_url (written before this) as the main mint.

// Repeated checkouts do not rewrite the record each time (only a stale 'last' is refreshed).
$row = Config::get('skipped_mints_' . $downStore);
$recent = time() - 60;
$row[$demo]['last'] = $recent;
Config::set('skipped_mints_' . $downStore, $row);
freshRequest();
try { Invoice::create($downStore, ['amount' => 21, 'currency' => 'sat']); } catch (Throwable $e) {}
check(Config::get('skipped_mints_' . $downStore)[$demo]['last'] === $recent, 'an unchanged notice is not rewritten');
$row[$demo]['last'] = time() - 700;
Config::set('skipped_mints_' . $downStore, $row);
freshRequest();
try { Invoice::create($downStore, ['amount' => 21, 'currency' => 'sat']); } catch (Throwable $e) {}
check(Config::get('skipped_mints_' . $downStore)[$demo]['last'] >= time() - 5, 'but a stale one is refreshed');

// The operator removes the refused backup: its notice goes, record included.
foreach (Config::getStoreBackupMints($downStore) as $b) {
    Config::removeStoreBackupMint((int)$b['id']);
}
check(Invoice::skippedMintNotices($downStore) === [], 'a mint the store no longer uses is no longer reported as skipped');
check(Config::get('skipped_mints_' . $downStore) === null, 'and its entry is dropped from the stored record');

echo "A store's mint that moves to keysets v3 only\n";
$v3Store = 'store_v';
$moving = startMint('moving');
Database::insert('stores', [
    'id' => $v3Store, 'name' => 'Moving shop', 'wallet_account_id' => Database::generateWalletAccountId(),
    'mint_url' => $moving, 'mint_unit' => 'sat',
    'seed_phrase' => 'legal winner thank year wave sausage worth useful legal winner thank yellow',
    'exchange_fee_percent' => 0, 'created_at' => Database::timestamp(),
]);
Invoice::initializeWalletForStore($v3Store, false);
$invoice = Invoice::create($v3Store, ['amount' => 300, 'currency' => 'sat']);
check(payAndPoll($moving, $invoice) === 'Settled' && Invoice::getBalance($v3Store) === 300, 'the store holds 300 sat there');
control($moving, 'v3', ['only' => true]);
freshRequest();
$before = quoteCount('moving');
$failure = null;
try {
    Invoice::create($v3Store, ['amount' => 21, 'currency' => 'sat']);
} catch (Throwable $e) {
    $failure = $e;
}
check($failure !== null && quoteCount('moving') === $before, 'no invoice is issued that could never be collected');
Invoice::recordCheckoutFailure($v3Store, $failure);
check(Config::get('checkout_failures_' . $v3Store)['reason'] === 'keyset_v3', 'the dashboard names keysets v3 as the cause');

freshRequest();
check(Invoice::getBalance($v3Store) === 300, 'the money held there is still shown');
$withdrawal = null;
try {
    $withdrawal = LightningAddress::meltToBolt11($v3Store, 'lnbc200n1lnbcmockmelt20');
} catch (Throwable $e) {
    $withdrawal = ['success' => false, 'error' => $e->getMessage()];
}
check(($withdrawal['success'] ?? false) !== true && Invoice::getBalance($v3Store) === 300,
    'it cannot be withdrawn over Lightning (which is why the dashboard does not promise that), and nothing is lost');

// What the dashboard tells the operator to do: switch the store to another mint, then
// export the old account from "Recover funds from a previous mint".
$account = (string)Database::fetchOne('SELECT wallet_account_id FROM stores WHERE id = ?', [$v3Store])['wallet_account_id'];
// (as admin.php update_store does once the operator confirms the stranding warning)
Config::updateStore($v3Store, ['mint_url' => $backup], true);
Invoice::readyStoreWallet($v3Store, 15.0);
$stranded = array_values(array_filter(Invoice::scanStrandedNamespaces(), fn($n) => $n['mint_url'] === $moving));
check(count($stranded) === 1 && $stranded[0]['amount'] === 300 && $stranded[0]['exportable'],
    'after the switch the old account is listed under "Recover funds from a previous mint"');
$export = Invoice::exportNamespaceAsToken($moving, 'sat', $account);
check($export['amount'] === 300 && is_string($export['token']), 'and exports as a Cashu token, without asking the mint');
$token = \Cashu\TokenSerializer::deserialize($export['token']);
check(\Cashu\Wallet::sumProofs($token->proofs) === 300
    && array_filter($token->proofs, fn($p) => \Cashu\Keyset::isV3Id($p->id)) === [],
    'the token carries the whole 300 sat on the mint\'s older keyset');

echo "The public receive endpoint\n";
$router = "$dataDir/router.php";
file_put_contents($router, '<?php define("CASHUPAY_DATA_DIR", ' . var_export($dataDir, true) . ');'
    . ' chdir(' . var_export($root, true) . ');'
    . ' require ' . var_export("$root/receive.php", true) . ';');
$port = startServer(['php', '-S', '127.0.0.1:{port}', $router], []);
Config::set('base_url', "http://127.0.0.1:$port");
$base = "http://127.0.0.1:$port/receive.php";
$shop = 'store_r';
$receiveMint = startMint('receive');
Database::insert('stores', [
    'id' => $shop, 'name' => 'Ecash shop', 'wallet_account_id' => Database::generateWalletAccountId(),
    'mint_url' => $receiveMint, 'mint_unit' => 'sat',
    'seed_phrase' => 'abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon about',
    'created_at' => Database::timestamp(),
]);
Invoice::initializeWalletForStore($shop, false);
[$code, $body] = http('GET', "$base?store_id=$shop&amount=8&format=json");
$request = json_decode($body, true);
check($code === 200 && isset($request["id"]), "a payment request is created (HTTP $code: " . substr($body, 0, 300) . ")");

$v3Id = '027f0dcd008156363a8418b88f38ddd5155a38c46a3f27c15c7eb40ec5f04cb4b3';
$v3Token = \Cashu\TokenSerializer::serializeV3($receiveMint,
    [new \Cashu\Proof($v3Id, 8, bin2hex(random_bytes(32)), '02' . str_repeat('11', 32))], 'sat');
[$code, $body] = http('POST', "$base?request_id=" . $request['id'], json_encode(['token' => $v3Token]));
check($code === 400 && str_contains($body, 'keysets v3') && str_contains($body, 'has not been taken'),
    "ecash on a keysets v3 keyset is refused (HTTP $code: " . substr($body, 0, 300) . ')');
check(PaymentRequest::getById($request['id'])['status'] === PaymentRequest::STATUS_PENDING,
    'and the request stays open for a real payment');

control($receiveMint, 'demo', ['enabled' => true]);
[$code, $body] = http('GET', "$base?store_id=$shop&amount=8&format=json");
check($code >= 400 && str_contains($body, 'cannot accept ecash'), "no new payment request against a test mint (HTTP $code)");
$token = \Cashu\TokenSerializer::serializeV3($receiveMint,
    [new \Cashu\Proof('00deadbeefcafe12', 8, bin2hex(random_bytes(32)), '02' . str_repeat('11', 32))], 'sat');
[$code, $body] = http('POST', "$base?request_id=" . $request['id'], json_encode(['token' => $token]));
check($code === 400 && str_contains($body, 'cannot accept ecash from this mint'), "nor ecash sent to an earlier one (HTTP $code)");
check(PaymentRequest::getById($request['id'])['status'] === PaymentRequest::STATUS_PENDING,
    'and that request is released again, not left bound to the refused token');

echo "mint usability: OK\n";
