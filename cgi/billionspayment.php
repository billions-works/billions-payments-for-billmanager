#!/usr/bin/php
<?php

declare(strict_types=1);

require_once '/usr/local/mgr5/include/php/billions-bridge/Manager.php';

function respond(int $status, string $body, ?string $location = null): void
{
    $phrases = [200 => 'OK', 302 => 'Found', 400 => 'Bad Request', 403 => 'Forbidden', 502 => 'Bad Gateway'];
    echo 'Status: ' . $status . ' ' . ($phrases[$status] ?? 'Error') . "\r\n";
    if ($location !== null) {
        echo 'Location: ' . $location . "\r\n";
        echo "Content-Type: text/html; charset=utf-8\r\nCache-Control: no-store\r\nReferrer-Policy: no-referrer\r\n\r\n";
        $url = htmlspecialchars($location, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo '<!doctype html><meta charset="utf-8"><meta name="referrer" content="no-referrer">',
            '<meta http-equiv="refresh" content="0;url=', $url, '">',
            '<title>Billions checkout</title><a rel="noreferrer" href="', $url, '">Continue to Billions checkout</a>';
        return;
    }
    echo "Content-Type: text/plain; charset=utf-8\r\nCache-Control: no-store\r\nReferrer-Policy: no-referrer\r\n\r\n", $body;
}

try {
    parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $query);
    $id = $query['elid'] ?? '';
    $ticket = $query['ticket'] ?? '';
    if (!is_string($id) || !is_string($ticket) || !BillionsManager::verifyCheckoutTicket($id, $ticket)) {
        respond(403, 'Reopen this payment from BILLmanager to continue.');
        exit;
    }
    $payment = BillionsManager::payment($id);
    $api = new BillionsApi($payment['api_url'] ?: 'https://api.billions.works', $payment['api_key']);
    $invoice = $payment['externalid'] !== ''
        ? $api->getInvoice($payment['externalid'])
        : $api->createInvoice(BillionsBridge::createPayload($payment));
    BillionsBridge::assertInvoiceMatches($invoice, $payment);
    $invoiceId = (string) ($invoice['id'] ?? '');
    $url = (string) ($invoice['invoice_url'] ?? '');
    $parts = parse_url($url);
    if (!preg_match('/^[0-9a-f-]{36}$/i', $invoiceId) || !is_array($parts)
        || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\r\n]/', $url)) {
        throw new BillionsError('Invalid invoice response');
    }
    $status = (string) ($invoice['status'] ?? '');
    if ($status === 'completed') {
        BillionsManager::mark('payment.setpaid', $id, $invoiceId);
    } elseif ($status === 'pending' || $status === 'processing') {
        BillionsManager::mark('payment.setinpay', $id, $invoiceId);
    } else {
        throw new BillionsError('Invoice is no longer payable');
    }
    respond(302, 'Redirecting to Billions checkout', $url);
} catch (Throwable $error) {
    error_log('Billions BILLmanager payment: ' . $error->getMessage());
    respond(502, 'Unable to open the payment page. Please try again later.');
}
