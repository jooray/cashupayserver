<?php
/**
 * NUT-18 Payment Request Endpoint
 *
 * This endpoint:
 * - Generates payment request QR codes (GET with ?store_id=X&amount=X)
 * - Receives token payments (POST with {store_id, token})
 * - Can be used as the transport target for payment requests
 */

require_once __DIR__ . '/includes/entrypoint_guard.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/payment_request.php';
require_once __DIR__ . '/includes/locks.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/urls.php';
require_once __DIR__ . '/includes/mint_helpers.php';
require_once __DIR__ . '/cashu-wallet-php/CashuWallet.php';

// Do NOT import Cashu\PaymentRequest here: it would shadow the application's own global
// PaymentRequest (includes/payment_request.php) for the whole file, and every
// PaymentRequest::getById()/create() would hit the library DTO, which has neither.
use Cashu\Wallet;
use Cashu\Transport;
use Cashu\TokenSerializer;

/**
 * Read a scalar request parameter. PHP turns `?x[]=1` into an array, which must not reach
 * a string-typed function (a TypeError there is an uncaught fatal on a public page), so an
 * array-shaped value is answered with a 400 here, at the boundary.
 */
function receiveParam(array $source, string $name, bool $json = true): ?string {
    if (!array_key_exists($name, $source) || $source[$name] === null) {
        return null;
    }
    $value = $source[$name];
    if (is_int($value) || is_float($value)) {
        $value = (string)$value;
    }
    if (!is_string($value)) {
        http_response_code(400);
        if ($json) {
            header('Content-Type: application/json');
            echo json_encode(['error' => "Invalid {$name} parameter"]);
        } else {
            echo 'Error: this link is not valid.';
        }
        exit;
    }
    return $value;
}

/**
 * Serialize a NUT-18 PaymentRequestPayload ({mint, unit, proofs}) as a token, so it can
 * go through the same checks and swap as a pasted token. Malformed input is a 400.
 */
function receivePayloadToken(array $payload): string {
    $mint = $payload['mint'] ?? null;
    $unit = $payload['unit'] ?? null;
    $rawProofs = $payload['proofs'] ?? null;
    if (!is_string($mint) || !is_string($unit) || !is_array($rawProofs) || $rawProofs === []
        || count($rawProofs) > 1000) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid payment: mint, unit and proofs are required']);
        exit;
    }
    $proofs = [];
    foreach ($rawProofs as $p) {
        if (!is_array($p) || !is_string($p['id'] ?? null) || !is_int($p['amount'] ?? null)
            || !is_string($p['secret'] ?? null) || !is_string($p['C'] ?? null)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid payment: malformed proof']);
            exit;
        }
        $dleq = null;
        if (is_array($p['dleq'] ?? null) && is_string($p['dleq']['e'] ?? null) && is_string($p['dleq']['s'] ?? null)) {
            $dleq = new \Cashu\DLEQWallet($p['dleq']['e'], $p['dleq']['s'], is_string($p['dleq']['r'] ?? null) ? $p['dleq']['r'] : null);
        }
        $proofs[] = new \Cashu\Proof($p['id'], $p['amount'], $p['secret'], $p['C'], $dleq,
            is_string($p['witness'] ?? null) ? $p['witness'] : null);
    }
    try {
        // Keep the DLEQ proofs: receive() verifies them.
        return \Cashu\TokenSerializer::serializeV4($mint, $proofs, $unit, null, true);
    } catch (Throwable $e) {
        // Keyset ids that do not fit V4 (old base64 ids) still have a V3 token.
        return \Cashu\TokenSerializer::serializeV3($mint, $proofs, $unit);
    }
}

/**
 * A refusal this endpoint raises itself. Its message is written for the payer and is
 * shown to them as is; anything else thrown below (PDOException, Error, ...) may carry
 * internals and is only logged.
 */
final class ReceiveRefusal extends Exception {}

/** The message a stranger may see for a failure: our own refusals and the wallet library's. */
function receivePublicMessage(Throwable $e, string $generic): string {
    if ($e instanceof ReceiveRefusal || $e instanceof \Cashu\CashuException) {
        return $e->getMessage();
    }
    error_log('CashuPayServer: receive.php ' . get_class($e) . ': ' . $e->getMessage()
        . ' at ' . $e->getFile() . ':' . $e->getLine());
    return $generic;
}

/** Most proofs one public receive may carry; each costs EC work and a mint round trip (C1). */
const RECEIVE_MAX_PROOFS = 100;

/** Per-store ceilings per minute, across all visitors (receive POSTs, new payment requests). */
const RECEIVE_STORE_LIMIT = 120;
const RECEIVE_REQUEST_STORE_LIMIT = 120;

// Last line of defence for a public endpoint: anything uncaught becomes a plain error
// answer, never PHP's fatal-error page (which, with display_errors on, prints the
// absolute server path and a stack trace to a stranger).
set_exception_handler(function (Throwable $e) {
    error_log('CashuPayServer: receive.php uncaught ' . get_class($e) . ': ' . $e->getMessage()
        . ' at ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
    }
    echo json_encode(['error' => 'Something went wrong. Please try again.']);
});

// Initialize database
if (!Database::isInitialized()) {
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Server not configured']);
    exit;
}

// Check setup complete
if (!Config::isSetupComplete()) {
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Server setup not complete']);
    exit;
}

/**
 * Handle POST - Receive token payment
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    // Rate limit: this endpoint is unauthenticated and does mint round-trips + EC crypto
    // per call. Throttle per client IP to prevent abuse. See FABLE-CASHUPAYSERVER-AUDIT (R1).
    if (!Security::checkRateLimit('receive', Security::getClientIp(), 20)) {
        http_response_code(429);
        echo json_encode(['error' => 'Too many requests. Please wait.']);
        exit;
    }

    // Cap the body before decoding it: post_max_size does not limit php://input, and
    // json_decode of a large body with colliding integer keys costs quadratic CPU (N8).
    // A token is at most MAX_TOKEN_LENGTH; the margin is for the JSON envelope.
    $maxBody = \Cashu\TokenSerializer::MAX_TOKEN_LENGTH + 16384;
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxBody) {
        http_response_code(413);
        echo json_encode(['error' => 'Request is too large']);
        exit;
    }
    $input = (string)file_get_contents('php://input', false, null, 0, $maxBody + 1);
    if (strlen($input) > $maxBody) {
        http_response_code(413);
        echo json_encode(['error' => 'Request is too large']);
        exit;
    }

    // Get JSON body. A JSON scalar ("x", 123) decodes to a non-array, and indexing it
    // used to throw outside any catch: refuse it. Non-JSON falls back to form fields.
    // The deepest legitimate body is payload > proofs > proof > dleq.
    $data = json_decode($input, true, 16);
    if (json_last_error() === JSON_ERROR_NONE && $data !== null && !is_array($data)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid request body']);
        exit;
    }
    if (!is_array($data) || $data === []) {
        $data = null;
    }

    if ($data === null) {
        // Form data
        $data = [
            'id' => receiveParam($_POST, 'id'),
            'token' => receiveParam($_POST, 'token'),
            'store_id' => receiveParam($_POST, 'store_id'),
        ];
    }

    $requestId = receiveParam($data, 'id') ?? receiveParam($_GET, 'request_id');
    $tokenString = receiveParam($data, 'token');
    // NUT-18 senders POST the payload to the transport target verbatim, so the store and
    // the request id arrive in the query string of the URL we published, not in the body.
    $storeId = receiveParam($data, 'store_id') ?? receiveParam($_GET, 'store_id');

    // A request id makes this a payment *for something*: it fixes the store, amount and
    // unit at publication time, and a retry after a lost response replays the original
    // result instead of crediting the same payment twice.
    $paymentRequest = null;
    if ($requestId !== null) {
        try {
            $paymentRequest = PaymentRequest::getById($requestId);
            $replay = $paymentRequest !== null ? PaymentRequest::storedResult($paymentRequest) : null;
            $expired = $paymentRequest !== null && PaymentRequest::isExpired($paymentRequest);
        } catch (Throwable $e) {
            // Public endpoint: never let a lookup failure become a PHP fatal (stack trace).
            error_log('CashuPayServer: payment request lookup failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Could not look up this payment request. Please try again.']);
            exit;
        }
        if ($paymentRequest === null) {
            http_response_code(404);
            echo json_encode(['error' => 'Unknown payment request']);
            exit;
        }

        if ($replay !== null) {
            echo json_encode($replay);
            exit;
        }

        if ($expired) {
            http_response_code(410);
            echo json_encode(['error' => 'This payment request has expired']);
            exit;
        }

        $storeId = (string)$paymentRequest['store_id'];
    }

    if (!$storeId) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing store_id parameter']);
        exit;
    }

    // NUT-18 senders POST a PaymentRequestPayload ({id, memo, mint, unit, proofs}), not a
    // serialized token. Rebuild the token from it so both shapes take one path.
    if (!$tokenString && is_array($data['proofs'] ?? null)) {
        $tokenString = receivePayloadToken($data);
    }
    if (!$tokenString) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing token']);
        exit;
    }

    // Verify store exists and is configured
    if (!Config::isStoreConfigured($storeId)) {
        http_response_code(400);
        echo json_encode(['error' => 'Store not found or not configured']);
        exit;
    }

    // A per-store ceiling on top of the per-network one: an attacker with many
    // addresses (or IPv6 /64s) still cannot keep a store's PHP workers busy with
    // mint round trips. Counted after the store check so unknown ids add no rows.
    if (!Security::checkRateLimit('receive_store', $storeId, RECEIVE_STORE_LIMIT)) {
        http_response_code(429);
        header('Retry-After: 60');
        echo json_encode(['error' => 'This shop is receiving many payments right now. Please wait a minute and send the same token again.']);
        exit;
    }

    // Validate the token's shape before any network work: this endpoint is public, and
    // contacting the mint first let a stream of malformed tokens tie up the PHP pool.
    if (!is_string($tokenString) || strlen($tokenString) > \Cashu\TokenSerializer::MAX_TOKEN_LENGTH) {
        http_response_code(400);
        echo json_encode(['error' => 'Token is missing or too large']);
        exit;
    }
    try {
        $parsed = \Cashu\TokenSerializer::deserialize($tokenString);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid token: ' . receivePublicMessage($e, 'it could not be read')]);
        exit;
    }
    // Refuse oversized and repeated tokens before any mint or EC work: one spent proof
    // copied 1000 times used to cost ~13 s of CPU per request (C1).
    if (count($parsed->proofs) > RECEIVE_MAX_PROOFS) {
        http_response_code(400);
        echo json_encode(['error' => 'This token has too many proofs (more than ' . RECEIVE_MAX_PROOFS
            . '). Send it in smaller parts, or swap it in your wallet first.']);
        exit;
    }
    $seenSecrets = [];
    foreach ($parsed->proofs as $p) {
        if (isset($seenSecrets[$p->secret])) {
            http_response_code(400);
            echo json_encode(['error' => 'This token contains the same proof more than once']);
            exit;
        }
        $seenSecrets[$p->secret] = true;
    }
    unset($seenSecrets);

    $secrets = array_map(fn($p) => $p->secret, $parsed->proofs);
    $claim = null;
    $wallet = null;
    $unit = Config::getStoreMintUnit($storeId);

    // One receive per store at a time. The checks below (claim, "does the wallet already
    // hold these secrets?") read the database before the swap imports anything, so two
    // concurrent posts of the same token could both pass them and both mark a payment
    // request paid while the store is credited once (S1, 2026-10-28). Receives are short
    // and rare; later ones wait instead of being refused. The lock is released when the
    // request ends, including on exit.
    // Waiting holds a PHP worker, so the wait stays short (a receive takes a few
    // seconds); the sender is told to retry instead.
    $receiveLock = cashupay_acquire_lock_wait('receive_' . $storeId, 10.0);
    if (!$receiveLock) {
        http_response_code(503);
        header('Retry-After: 10');
        echo json_encode(['error' => 'This shop is busy receiving another payment. Please send the same token again in a few seconds.']);
        exit;
    }

    try {
        // Initialize wallet with store's configuration
        $mintUrl = Config::getStoreMintUrl($storeId);
        $seed = Config::getStoreSeedPhrase($storeId);
        $dbPath = Database::getDbPath();
        if ($paymentRequest !== null) {
            // A published request names the mint and unit it asked to be paid in. Pay it
            // there while that mint is still one the shop receives with (primary or an
            // enabled backup); after the shop dropped it, ask for a new request instead
            // of receiving into a wallet nobody looks at (REL-06).
            $requestMint = \Cashu\MintClient::canonicalizeMintUrl((string)$paymentRequest['mint_url']);
            $requestUnit = strtolower((string)$paymentRequest['unit']);
            $usable = false;
            foreach (Config::getStoreWalletAccounts($storeId) as $account) {
                if ($account['enabled'] && $account['unit'] === $requestUnit
                    && \Cashu\MintClient::canonicalizeMintUrl($account['mint_url']) === $requestMint) {
                    $usable = true;
                    $mintUrl = $account['mint_url'];
                    $unit = $account['unit'];
                    break;
                }
            }
            if (!$usable) {
                throw new ReceiveRefusal('This payment request is out of date: the shop has changed how it accepts payments. Ask the shop for a new payment request. Your ecash has not been taken.');
            }
        }

        // Reject a token for the wrong mint or unit before loading keysets from it.
        if (\Cashu\MintClient::canonicalizeMintUrl($parsed->mint) !== \Cashu\MintClient::canonicalizeMintUrl($mintUrl)) {
            throw new ReceiveRefusal('Token is from a different mint');
        }
        if (strtolower($parsed->unit) !== strtolower($unit)) {
            throw new ReceiveRefusal("Token unit ({$parsed->unit}) does not match this store ({$unit})");
        }

        $accountId = Config::getStoreWalletAccountId($storeId);
        $wallet = new Wallet($mintUrl, $unit, $dbPath, $accountId);
        $wallet->loadMint();
        $wallet->initFromMnemonic($seed);
        if ($wallet->requiresRecovery()) {
            // The shop's wallet is still being restored and cannot take payments yet.
            // Refuse before claiming, with words the payer can act on (REL-06).
            throw new ReceiveRefusal('This shop cannot accept ecash payments at the moment. Your ecash has not been taken; please try again later or pay another way.');
        }
        // Ecash on a keysets v3 keyset cannot be checked or swapped by this server: refuse
        // it before the request is bound to it or the mint is asked anything.
        foreach ($parsed->proofs as $proof) {
            if (\Cashu\Keyset::isV3Id($proof->id)) {
                throw new ReceiveRefusal('This shop cannot accept this ecash: it uses a newer key type (keysets v3) that the shop\'s software does not support yet. Your ecash has not been taken; please pay another way.');
            }
        }
        $wallet->resolveShortKeysetIds($parsed->proofs);
        $secrets = array_map(fn($p) => $p->secret, $parsed->proofs);

        if ($paymentRequest !== null) {
            if (strtolower($paymentRequest['unit']) !== strtolower($unit)) {
                throw new ReceiveRefusal('This payment request is for a different currency');
            }

            // Bind the request to these proofs before anything moves, so a second token
            // cannot pay it too and a retry is answered from what happened to these.
            $claim = PaymentRequest::claim($paymentRequest, $secrets);
            if ($claim === 'paid') {
                echo json_encode(PaymentRequest::storedResult(PaymentRequest::getById($paymentRequest['id'])) ?? ['success' => true]);
                exit;
            }
            if ($claim === 'busy') {
                $claim = null;
                http_response_code(409);
                echo json_encode(['error' => 'This payment request is already being paid with another token. Do not pay again; if that payment fails, the request can be paid then.']);
                exit;
            }
            if ($claim === 'same') {
                // A retry of the token we are already handling. Answer from the wallet:
                // the swap may have finished (or failed) after the first answer was lost.
                // A claim this fresh may still be mid-swap in another request; recovering
                // that journal under it would race it, so only older claims are driven.
                $current = PaymentRequest::getById($paymentRequest['id']);
                if (time() - (int)($current['receiving_since'] ?? 0) >= 120) {
                    // Record the swap's output plan before recovery may settle it, so
                    // spent inputs alone never count as paid (CPS-01).
                    PaymentRequest::rememberSwapPlans($wallet);
                    $wallet->recoverPendingSwaps();
                    $current = PaymentRequest::getById($paymentRequest['id']);
                }
                $state = PaymentRequest::receiptState($wallet, $secrets, (int)($current['receiving_since'] ?? PHP_INT_MAX),
                    PaymentRequest::swapPlan($current ?? []));
                if ($state['state'] === 'paid') {
                    $response = ['success' => true, 'id' => $paymentRequest['id'], 'amount' => $state['amount'], 'unit' => $unit];
                    PaymentRequest::markPaid($paymentRequest, $state['amount'], $response);
                    echo json_encode($response);
                    exit;
                }
                if ($state['state'] === 'pending') {
                    http_response_code(503);
                    header('Retry-After: 30');
                    echo json_encode(['error' => 'This payment is still being confirmed with the mint. Do not pay again; send this same token again in a minute to check.']);
                    exit;
                }
                // Released: the earlier attempt never took the money. Try again now.
                PaymentRequest::release($paymentRequest, $secrets);
                $claim = PaymentRequest::claim($paymentRequest, $secrets);
                if ($claim !== 'claimed') {
                    http_response_code(409);
                    echo json_encode(['error' => 'This payment request is already being paid. Do not pay again.']);
                    exit;
                }
            } elseif (PaymentRequest::secretsKnown($wallet, $secrets)) {
                // A fresh bind to proofs this wallet already holds (or is swapping right
                // now): a donation or another request's payment, replayed. It can never
                // be a new payment for this request (C3/M-1).
                PaymentRequest::release($paymentRequest, $secrets);
                $claim = null;
                http_response_code(400);
                echo json_encode(['error' => 'This shop has already received this token, so it cannot pay this request. Pay with new ecash from your wallet.']);
                exit;
            }

            // NUT-18: the requested amount is net of the mint's input fee (the payer adds
            // it). Wallets written before that rule send exactly the amount; accept those
            // too rather than refuse a customer, and note the few units the fee costs.
            // "A few units" is bounded: at most the fee for the minimal power-of-two
            // split of the requested amount. The payer picks the proof count (up to the
            // cap above), so an unbounded shortfall let a request be paid ~10 % short (Obs 4).
            $gross = $parsed->getAmount();
            $net = $gross - $wallet->calculateFee($parsed->proofs);
            $requested = (int)$paymentRequest['amount'];
            if ($gross < $requested) {
                throw new ReceiveRefusal(
                    'This token is for ' . $gross . ' ' . $unit
                    . ', but the request asks for ' . $requested . ' ' . $unit
                );
            }
            if ($net < $requested) {
                $feePpk = 0;
                foreach ($parsed->proofs as $p) {
                    $feePpk = max($feePpk, $wallet->getInputFeePpk($p->id));
                }
                $minimalProofs = substr_count(decbin($requested), '1');
                $allowedShortfall = intdiv($minimalProofs * $feePpk + 999, 1000);
                if ($requested - $net > $allowedShortfall) {
                    throw new ReceiveRefusal(
                        'This token is worth ' . $net . ' ' . $unit . ' after the mint\'s fee, but the request asks for '
                        . $requested . ' ' . $unit . '. Send a token that covers the amount plus the mint\'s fee.'
                    );
                }
                error_log("CashuPayServer: payment request {$paymentRequest['id']}: sender did not add the mint fee "
                    . "({$net} of {$requested} {$unit} after fees); accepted");
            }
        }

        // New payments only: a mint that says its money is not real (NUT-06 demo) or
        // offers this unit only on keysets v3. Checked after the request's claim, so a
        // retry of a token already being handled is answered from what happened to it
        // (above) rather than told it was not taken; a fresh claim is released by the
        // error path below, as for any refusal.
        if (MintHelpers::walletProblem($wallet) !== null) {
            throw new ReceiveRefusal('This shop cannot accept ecash from this mint at the moment. Your ecash has not been taken; please pay another way.');
        }

        // Receive the token
        $proofs = $wallet->receive($tokenString);
        $amount = Wallet::sumProofs($proofs);

        $response = [
            'success' => true,
            'amount' => $amount,
            'unit' => $unit,
            'proofs_count' => count($proofs),
        ];

        if ($paymentRequest !== null) {
            $response['id'] = $paymentRequest['id'];
            // Store the result before returning it: if this write fails the proofs are
            // already ours, and the background check finishes the request from the
            // wallet's state instead.
            PaymentRequest::markPaid($paymentRequest, $amount, $response);
            error_log("CashuPayServer: payment request {$paymentRequest['id']} paid: $amount $unit");
        }

        echo json_encode($response);

    } catch (Throwable $e) {
        // This endpoint is public and its input is a stranger's token. Anything the
        // parser or the mint throws must become an answer, never a PHP fatal (which,
        // with display_errors on, prints a stack trace to that stranger).
        error_log('CashuPayServer: receive failed: ' . $e->getMessage());
        if ($paymentRequest !== null && $claim !== null && $wallet !== null) {
            // Did the money move? Only a refused token frees the request; a swap left
            // in flight keeps it bound so the payer is told not to pay again.
            try {
                // A swap left in flight keeps its journal; record its plan now (CPS-01).
                PaymentRequest::rememberSwapPlans($wallet);
                $current = PaymentRequest::getById($paymentRequest['id']);
                $state = PaymentRequest::receiptState($wallet, $secrets, (int)($current['receiving_since'] ?? PHP_INT_MAX),
                    PaymentRequest::swapPlan($current ?? []));
            } catch (Throwable $stateError) {
                $state = ['state' => 'pending', 'amount' => 0];
            }
            if ($state['state'] === 'pending') {
                http_response_code(503);
                header('Retry-After: 30');
                echo json_encode(['error' => 'The mint did not confirm this payment yet. Do not pay again; send this same token again in a minute to check.']);
                exit;
            }
            if ($state['state'] === 'released') {
                PaymentRequest::release($paymentRequest, $secrets);
            }
        }
        $public = $e instanceof ReceiveRefusal || $e instanceof \Cashu\CashuException;
        http_response_code($public ? 400 : 500);
        echo json_encode(['error' => receivePublicMessage($e, 'Something went wrong while receiving this token. Please try again in a minute.')]);
    }
    exit;
}

/**
 * Handle GET - Generate payment request
 */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Status of a published request, for the request page to show "Paid". The id is
    // 16 random bytes, so knowing it is what entitles one to ask.
    if (is_string($_GET['status'] ?? null) && is_string($_GET['request_id'] ?? null)) {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        try {
            $row = PaymentRequest::getById($_GET['request_id']);
        } catch (Throwable $e) {
            $row = null;
        }
        if ($row === null) {
            http_response_code(404);
            echo json_encode(['error' => 'Unknown payment request']);
            exit;
        }
        echo json_encode([
            'status' => PaymentRequest::isExpired($row) ? 'expired' : $row['status'],
            'receivedAmount' => $row['received_amount'] !== null ? (int)$row['received_amount'] : null,
            // receivedAmount is in the unit's smallest step (cents for USD): show this.
            'receivedFormatted' => $row['received_amount'] !== null
                ? Config::unitFor((string)$row['unit'])->format((int)$row['received_amount']) : null,
            'unit' => $row['unit'],
        ]);
        exit;
    }

    $format = is_string($_GET['format'] ?? null) ? $_GET['format'] : 'html';
    $wantJson = $format === 'json';
    $storeId = receiveParam($_GET, 'store_id', $wantJson);
    $rawAmount = trim((string)receiveParam($_GET, 'amount', $wantJson));
    $memo = receiveParam($_GET, 'memo', $wantJson);
    // Resolved once the store's unit is known: the form asks fiat stores for major units
    // ("1.23"), and an integer cast turned that into 1 cent.
    $amount = 0;

    // The store list is only for the operator's own convenience. This page is public,
    // so an anonymous visitor gets the picker only when the operator has opted in with
    // `receive_public_store_list`; otherwise they need a link that names the store.
    $showStoreList = Auth::isLoggedIn() || (bool)Config::get('receive_public_store_list');
    $stores = $showStoreList
        ? Database::fetchAll("SELECT id, name, mint_unit FROM stores WHERE mint_url IS NOT NULL AND seed_phrase IS NOT NULL ORDER BY created_at DESC")
        : [];

    /**
     * The amount field must agree with the parser that reads it (Unit::parse), and both
     * use Config::unitDecimals — the same rule the invoice pricing uses.
     */
    $amountField = function (string $unit): array {
        $u = Config::unitFor($unit);
        $d = $u->decimals;
        $step = $d > 0 ? '0.' . str_repeat('0', $d - 1) . '1' : '1';
        $label = 'Amount (' . strtoupper($u->code) . ')';
        if ($d === 0 && !in_array($u->code, ['sat', 'msat'], true)) {
            $label = 'Amount (in the smallest ' . strtoupper($u->code) . ' unit)';
        }
        return [
            'decimals' => $d,
            'step' => $step,
            'min' => $step,
            'placeholder' => $d > 0 ? '1.' . str_repeat('0', min($d, 2)) : '100',
            'label' => $label,
        ];
    };

    if (!$storeId && !$showStoreList) {
        http_response_code(400);
        if ($format === 'json') {
            header('Content-Type: application/json');
            echo json_encode(['error' => 'store_id required. Use ?store_id=X&amount=Y']);
        } else {
            echo 'Error: this link is incomplete. Ask the merchant for a payment-request link that names the store.';
        }
        exit;
    }

    // If no store_id provided, show store selector
    if (!$storeId) {
        if ($format === 'json') {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'store_id required. Use ?store_id=X&amount=Y']);
            exit;
        }

        // Show store selector form
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Payment - CashuPayServer</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%);
            color: #e2e8f0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        .card {
            background: rgba(30, 41, 59, 0.8);
            border-radius: 24px;
            padding: 2rem;
            width: 100%;
            max-width: 400px;
            backdrop-filter: blur(20px);
        }
        h1 { font-size: 1.5rem; margin-bottom: 1.5rem; text-align: center; }
        .form-group { margin-bottom: 1rem; }
        label { display: block; margin-bottom: 0.5rem; font-weight: 500; }
        input, select {
            width: 100%;
            padding: 0.75rem 1rem;
            border: 1px solid rgba(255,255,255,0.1);
            background: rgba(0,0,0,0.2);
            border-radius: 12px;
            color: inherit;
            font-size: 1rem;
        }
        input:focus, select:focus { outline: none; border-color: #f7931a; }
        .btn {
            width: 100%;
            padding: 0.875rem 1.5rem;
            background: linear-gradient(135deg, #f7931a 0%, #ff6b00 100%);
            border: none;
            border-radius: 12px;
            color: white;
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            margin-top: 1rem;
        }
        .btn:hover { transform: translateY(-1px); }
        .help-text { font-size: 0.85rem; color: #a0aec0; margin-top: 0.25rem; }
    </style>
</head>
<body>
    <div class="card">
        <h1>Request Payment</h1>
        <?php if (empty($stores)): ?>
            <p style="color: #a0aec0; text-align: center;">No configured stores found. Please complete setup in the admin panel.</p>
        <?php else: ?>
        <form method="GET" id="request-form">
            <div class="form-group">
                <label>Store</label>
                <select name="store_id" id="store-select" required onchange="updateAmountLabel()">
                    <option value="">Select a store...</option>
                    <?php foreach ($stores as $store): ?>
                        <?php $f = $amountField((string)($store['mint_unit'] ?? 'sat')); ?>
                        <option value="<?php echo htmlspecialchars($store['id']); ?>" data-label="<?php echo htmlspecialchars($f['label']); ?>" data-step="<?php echo htmlspecialchars($f['step']); ?>" data-placeholder="<?php echo htmlspecialchars($f['placeholder']); ?>">
                            <?php echo htmlspecialchars($store['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label id="amount-label">Amount</label>
                <input type="number" name="amount" id="amount-input" placeholder="100" min="1" required>
            </div>
            <div class="form-group">
                <label>Memo (optional)</label>
                <input type="text" name="memo" placeholder="Payment for...">
            </div>
            <button type="submit" class="btn">Generate Request</button>
        </form>
        <script>
            function updateAmountLabel() {
                const select = document.getElementById('store-select');
                const selectedOption = select.options[select.selectedIndex];
                const data = selectedOption?.dataset || {};
                document.getElementById('amount-label').textContent = data.label || 'Amount';

                const amountInput = document.getElementById('amount-input');
                amountInput.placeholder = data.placeholder || '100';
                amountInput.min = data.step || '1';
                amountInput.step = data.step || '1';
            }
        </script>
        <?php endif; ?>
    </div>
</body>
</html>
        <?php
        exit;
    }

    // Verify store exists and is configured
    if (!Config::isStoreConfigured($storeId)) {
        if ($format === 'json') {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Store not found or not configured']);
            exit;
        }
        http_response_code(400);
        echo "Error: Store not found or not configured";
        exit;
    }

    // Get store config
    $mintUrl = Config::getStoreMintUrl($storeId);
    $unit = Config::getStoreMintUnit($storeId);

    // Parse the amount in the store's own unit. A fiat store's form asks for major units
    // ("1.23"), which must become 123 cents, not 1.
    if ($rawAmount !== '') {
        try {
            $amount = Config::unitFor($unit)->parse($rawAmount);
        } catch (Throwable $e) {
            $amount = 0;
        }
    }

    if ($amount <= 0) {
        // Show form if no amount specified
        if ($format === 'json') {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Amount required. Use ?store_id=X&amount=Y']);
            exit;
        }

        // Show simple form with store pre-selected
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Payment - CashuPayServer</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%);
            color: #e2e8f0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        .card {
            background: rgba(30, 41, 59, 0.8);
            border-radius: 24px;
            padding: 2rem;
            width: 100%;
            max-width: 400px;
            backdrop-filter: blur(20px);
        }
        h1 { font-size: 1.5rem; margin-bottom: 1.5rem; text-align: center; }
        .form-group { margin-bottom: 1rem; }
        label { display: block; margin-bottom: 0.5rem; font-weight: 500; }
        input {
            width: 100%;
            padding: 0.75rem 1rem;
            border: 1px solid rgba(255,255,255,0.1);
            background: rgba(0,0,0,0.2);
            border-radius: 12px;
            color: inherit;
            font-size: 1rem;
        }
        input:focus { outline: none; border-color: #f7931a; }
        .btn {
            width: 100%;
            padding: 0.875rem 1.5rem;
            background: linear-gradient(135deg, #f7931a 0%, #ff6b00 100%);
            border: none;
            border-radius: 12px;
            color: white;
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            margin-top: 1rem;
        }
        .btn:hover { transform: translateY(-1px); }
    </style>
</head>
<body>
    <div class="card">
        <h1>Request Payment</h1>
        <form method="GET">
            <input type="hidden" name="store_id" value="<?php echo htmlspecialchars($storeId); ?>">
            <?php $f = $amountField($unit); ?>
            <div class="form-group">
                <label><?php echo htmlspecialchars($f['label']); ?></label>
                <input type="number" name="amount"
                       placeholder="<?php echo htmlspecialchars($f['placeholder']); ?>"
                       min="<?php echo htmlspecialchars($f['min']); ?>"
                       step="<?php echo htmlspecialchars($f['step']); ?>"
                       required>
            </div>
            <div class="form-group">
                <label>Memo (optional)</label>
                <input type="text" name="memo" placeholder="Payment for...">
            </div>
            <button type="submit" class="btn">Generate Request</button>
        </form>
    </div>
</body>
</html>
        <?php
        exit;
    }

    // Generating a request writes a row and makes mint round-trips, and this page is
    // public: throttle it per client IP like the POST side.
    if (!Security::checkRateLimit('receive_request', Security::getClientIp(), 30)) {
        http_response_code(429);
        if ($format === 'json') {
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Too many requests. Please wait.']);
        } else {
            echo 'Too many payment requests from your network. Please wait a minute and try again.';
        }
        exit;
    }
    if (!Security::checkRateLimit('receive_request_store', $storeId, RECEIVE_REQUEST_STORE_LIMIT)) {
        http_response_code(429);
        header('Retry-After: 60');
        if ($format === 'json') {
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Too many payment requests for this shop. Please wait a minute.']);
        } else {
            echo 'Too many payment requests for this shop right now. Please wait a minute and try again.';
        }
        exit;
    }

    try {
        // Initialize wallet with store's configuration
        // Create payment request with HTTP transport to this endpoint
        // Persist the request before publishing it. The row fixes the store, amount and
        // unit the QR code promised, so the receiving endpoint can check a payment
        // against what was actually asked for rather than accepting whatever arrives.
        // The mint is reached first: a mint that is down (or a flood of requests while
        // it is) must not leave rows behind for requests nobody can pay.
        $wallet = new Wallet($mintUrl, $unit);
        $wallet->loadMint();
        // No new payment request against a test mint or a keysets-v3-only mint.
        $problem = MintHelpers::walletProblem($wallet);
        if ($problem !== null) {
            error_log('CashuPayServer: payment request refused for store ' . $storeId . ': ' . $problem->getMessage());
            throw new Exception('This shop cannot accept ecash payments at the moment. Please pay another way.');
        }

        $stored = PaymentRequest::create($storeId, $amount, $unit, $mintUrl, $memo);

        // The sender POSTs straight to this URL, so it has to carry the request id.
        $receiveUrl = Urls::receive()
            . (str_contains(Urls::receive(), '?') ? '&' : '?')
            . 'request_id=' . urlencode($stored['id']);

        $pr = $wallet->createHttpPaymentRequest($amount, $receiveUrl, $memo);
        // Publish our own request id rather than the library's random one, so the id in
        // the QR is the id this server can resolve.
        $pr->id = $stored['id'];
        $prString = $pr->serialize();
        // NUT-26 encoding of the same request: shorter, and an all-uppercase string
        // makes a smaller QR code. Offered as an alternative; every wallet reads creqA.
        $prStringB = $pr->serializeB();
        $statusUrl = Urls::receive() . (str_contains(Urls::receive(), '?') ? '&' : '?')
            . 'status=1&request_id=' . urlencode($stored['id']);

        // Return based on format
        if ($format === 'json') {
            header('Content-Type: application/json');
            echo json_encode([
                'id' => $pr->id,
                'amount' => $pr->amount,
                'unit' => $pr->unit,
                'memo' => $pr->memo,
                'mint' => $mintUrl,
                'store_id' => $storeId,
                'expiresAt' => (int)$stored['expires_at'],
                'request' => $prString,
                'requestB' => $prStringB,
                'statusUrl' => $statusUrl,
            ]);
            exit;
        }

        // HTML format - show QR code
        $unitHelper = $wallet->getUnitHelper();
        $formattedAmount = $unitHelper->format($amount);
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Request - <?php echo htmlspecialchars($formattedAmount); ?></title>
    <script src="<?php echo htmlspecialchars(Urls::asset('js/vendor/qrcode-generator.js')); ?>"></script>
    <script src="<?php echo htmlspecialchars(Urls::asset('js/qr-canvas.js')); ?>"></script>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%);
            color: #e2e8f0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        .card {
            background: rgba(30, 41, 59, 0.8);
            border-radius: 24px;
            padding: 2rem;
            width: 100%;
            max-width: 400px;
            backdrop-filter: blur(20px);
            text-align: center;
        }
        h1 { font-size: 1.5rem; margin-bottom: 0.5rem; }
        .amount { font-size: 2rem; font-weight: 700; color: #f7931a; margin-bottom: 0.5rem; }
        .memo { color: #a0aec0; margin-bottom: 1.5rem; }
        .qr-container {
            background: white;
            padding: 1rem;
            border-radius: 16px;
            display: inline-block;
            margin-bottom: 1.5rem;
        }
        .request-string {
            background: rgba(0,0,0,0.2);
            padding: 0.75rem;
            border-radius: 8px;
            font-size: 0.75rem;
            word-break: break-all;
            color: #a0aec0;
            margin-bottom: 1rem;
            max-height: 80px;
            overflow-y: auto;
        }
        .btn {
            padding: 0.75rem 1.5rem;
            background: rgba(255,255,255,0.1);
            border: 1px solid rgba(255,255,255,0.2);
            border-radius: 12px;
            color: white;
            font-weight: 500;
            cursor: pointer;
        }
        .btn:hover { background: rgba(255,255,255,0.15); }
        .status { margin-top: 1rem; font-size: 0.9rem; color: #a0aec0; }
    </style>
</head>
<body>
    <div class="card">
        <h1>Payment Request</h1>
        <div class="amount"><?php echo htmlspecialchars($formattedAmount); ?></div>
        <?php if ($memo): ?>
        <div class="memo"><?php echo htmlspecialchars($memo); ?></div>
        <?php endif; ?>

        <div class="qr-container" id="qr-container"></div>

        <div class="request-string" id="request-string"><?php echo htmlspecialchars($prString); ?></div>

        <button class="btn" onclick="copyRequest()">Copy Request</button>
        <button class="btn" id="toggle-format" onclick="toggleFormat()" style="margin-top: 0.5rem;">Wallet can't read it? Show the compact code</button>

        <div class="status" id="status">Scan with a Cashu wallet to pay</div>
    </div>

    <script>
        const requests = { a: <?php echo json_encode($prString); ?>, b: <?php echo json_encode($prStringB); ?> };
        const statusUrl = <?php echo json_encode($statusUrl); ?>;
        let shown = 'a';
        const idleText = 'Scan with a Cashu wallet to pay';

        function drawQr() {
            const box = document.getElementById('qr-container');
            box.innerHTML = '';
            if (typeof QRious === 'undefined') {
                box.innerHTML = '<p style="color:#666;padding:2rem;">QR code failed to load</p>';
                return;
            }
            document.getElementById('request-string').textContent = requests[shown];
            // A request too long for a QR code throws; the text and Copy button still work.
            try {
                const canvas = document.createElement('canvas');
                box.appendChild(canvas);
                new QRious({
                    element: canvas,
                    value: requests[shown],
                    size: 200,
                    backgroundAlpha: 1,
                    foreground: '#000000',
                    background: '#ffffff',
                    level: 'L'
                });
            } catch (e) {
                box.innerHTML = '<p style="color:#666;padding:2rem;">This request is too long for a QR code. Use "Copy Request" and paste it into the wallet instead.</p>';
            }
        }

        // creqA is what every NUT-18 wallet reads; creqB (NUT-26) is shorter and some
        // newer wallets prefer it. Both describe the same request.
        function toggleFormat() {
            shown = shown === 'a' ? 'b' : 'a';
            document.getElementById('toggle-format').textContent = shown === 'a'
                ? "Wallet can't read it? Show the compact code"
                : 'Show the standard code';
            drawQr();
        }

        // Copy to clipboard
        function copyRequest() {
            const text = requests[shown];
            const done = (ok) => {
                const status = document.getElementById('status');
                if (status.dataset.final) return;
                status.textContent = ok ? 'Copied to clipboard!' : 'Could not copy. Press and hold the code to copy it.';
                setTimeout(() => { if (!status.dataset.final) status.textContent = idleText; }, 2000);
            };
            // navigator.clipboard only exists on HTTPS pages (and localhost).
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(() => done(true), () => done(fallbackCopy(text)));
            } else {
                done(fallbackCopy(text));
            }
        }

        function fallbackCopy(text) {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            let ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {
                ok = false;
            }
            document.body.removeChild(area);
            return ok;
        }

        // Tell the person holding this screen when the money has arrived.
        async function pollStatus() {
            try {
                const response = await fetch(statusUrl, { cache: 'no-store' });
                const data = await response.json();
                const status = document.getElementById('status');
                if (data.status === 'paid') {
                    status.dataset.final = '1';
                    const received = data.receivedFormatted
                        ?? (data.receivedAmount !== null ? `${data.receivedAmount} ${String(data.unit).toUpperCase()}` : null);
                    status.textContent = 'Paid ✓' + (received !== null ? ` (${received} received)` : '');
                    status.style.color = '#48bb78';
                    status.style.fontWeight = '600';
                    return;
                }
                if (data.status === 'expired') {
                    status.dataset.final = '1';
                    status.textContent = 'This request has expired. Create a new one to get paid.';
                    return;
                }
                if (data.status === 'receiving' && !status.dataset.final) {
                    status.textContent = 'Payment arriving — confirming with the mint…';
                }
            } catch (e) {
                // Network hiccup: keep polling.
            }
            setTimeout(pollStatus, 3000);
        }
        // Start watching for the payment before drawing, so a drawing failure cannot stop it.
        setTimeout(pollStatus, 3000);
        drawQr();
    </script>
</body>
</html>
        <?php
    } catch (Throwable $e) {
        error_log('CashuPayServer: payment request generation failed: ' . $e->getMessage());
        // A PHP Error (not an Exception) is a bug, and its message names internals.
        $message = $e instanceof Exception ? $e->getMessage() : 'Could not create the payment request. Please try again.';
        if ($format === 'json') {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['error' => $message]);
        } else {
            http_response_code(500);
            echo "Error: " . htmlspecialchars($message);
        }
    }
    exit;
}

// Method not allowed
http_response_code(405);
header('Content-Type: application/json');
echo json_encode(['error' => 'Method not allowed']);
