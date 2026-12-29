<?php

declare(strict_types=1);

require_once __DIR__ . '/Billions.php';

final class BillionsManager
{

    private const CHECKOUT_KEY_PATH = '/usr/local/mgr5/var/billions-checkout.key';
    private const CHECKOUT_TTL = 300;

    public static function issueCheckoutTicket(string $id): string
    {
        if (!ctype_digit($id)) {
            throw new BillionsError('Invalid BILLmanager payment ID');
        }
        $expires = (string) (time() + self::CHECKOUT_TTL);
        return $expires . '.' . self::checkoutSignature($id, $expires, self::checkoutKey());
    }

    public static function verifyCheckoutTicket(string $id, string $ticket): bool
    {
        if (!ctype_digit($id) || !preg_match('/\A([0-9]{1,12})\.([a-f0-9]{64})\z/', $ticket, $parts)
            || (int) $parts[1] < time()) {
            return false;
        }
        $key = @file_get_contents(self::CHECKOUT_KEY_PATH, false, null, 0, 33);
        return is_string($key) && strlen($key) === 32
            && hash_equals(self::checkoutSignature($id, $parts[1], $key), $parts[2]);
    }

    private static function checkoutSignature(string $id, string $expires, string $key): string
    {
        return hash_hmac('sha256', 'billions-checkout:' . $id . ':' . $expires, $key);
    }

    private static function checkoutKey(): string
    {
        $mask = umask(0077);
        try {
            $file = fopen(self::CHECKOUT_KEY_PATH, 'c+b');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new BillionsError('Unable to open the checkout key');
        }

        try {
            if (!flock($file, LOCK_EX)) {
                throw new BillionsError('Unable to lock the checkout key');
            }
            $key = stream_get_contents($file, 33);
            if ($key === '') {
                $key = random_bytes(32);
                if (fwrite($file, $key) !== 32 || !fflush($file)) {
                    ftruncate($file, 0);
                    throw new BillionsError('Unable to write the checkout key');
                }
            }
            if (!is_string($key) || strlen($key) !== 32) {
                throw new BillionsError('Invalid checkout key');
            }
            return $key;
        } finally {
            fclose($file);
        }
    }
    /** @param array<string, string> $parameters */
    public static function query(string $function, array $parameters, ?string $auth = null): SimpleXMLElement
    {
        if (!preg_match('/^payment\.[a-z]+$/', $function)) {
            throw new BillionsError('Invalid BILLmanager function');
        }
        $command = '/usr/local/mgr5/sbin/mgrctl -m billmgr -o xml ' . escapeshellarg($function);
        foreach ($parameters as $key => $value) {
            if (!preg_match('/^[a-z]+$/', $key)) {
                throw new BillionsError('Invalid BILLmanager parameter');
            }
            $command .= ' ' . $key . '=' . escapeshellarg($value);
        }
        if ($auth !== null) {
            $command .= ' auth=' . escapeshellarg($auth);
        }
        $output = [];
        $exit = 0;
        exec($command, $output, $exit);
        $xml = @simplexml_load_string(implode("\n", $output), SimpleXMLElement::class, LIBXML_NONET);
        if ($exit !== 0 || $xml === false || isset($xml->error)) {
            throw new BillionsError('BILLmanager ' . $function . ' failed');
        }
        return $xml;
    }

    /** @return array<string, string> */
    public static function payment(string $id, ?string $auth = null): array
    {
        if (!ctype_digit($id)) {
            throw new BillionsError('Invalid payment ID');
        }
        return BillionsBridge::payment(self::query('payment.info', ['elid' => $id], $auth));
    }

    public static function mark(string $command, string $id, string $invoiceId): void
    {
        if (!in_array($command, ['payment.setinpay', 'payment.setpaid', 'payment.setnopay'], true)
            || !ctype_digit($id) || !preg_match('/^[0-9a-f-]{36}$/i', $invoiceId)) {
            throw new BillionsError('Invalid payment update');
        }
        self::query($command, ['elid' => $id, 'externalid' => $invoiceId]);
    }
}
