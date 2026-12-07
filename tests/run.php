<?php

declare(strict_types=1);
/**
 * Unit tests without FOSSBilling: API client (transport stub), amounts, signature check, payment references.
 * Run: php tests/run.php
 */
define('SYSTEM_URL', 'https://billing.example.com/');

// Minimal stand-ins for the FOSSBilling classes the adapter refers to.
if (!interface_exists('FOSSBilling\InjectionAwareInterface')) {
    eval('namespace FOSSBilling; interface InjectionAwareInterface {}');
}
if (!class_exists('Payment_Exception')) {
    eval('class Payment_Exception extends Exception { public function __construct(string $m, ?array $v = null, int $c = 0) { parent::__construct(strtr($m, $v ?? []), $c); } }');
}
if (!class_exists('Pimple\Container')) {
    eval('namespace Pimple; class Container implements \ArrayAccess { private $v = []; public function offsetExists($k): bool { return isset($this->v[$k]); } public function offsetGet($k): mixed { return $this->v[$k]; } public function offsetSet($k, $x): void { $this->v[$k] = $x; } public function offsetUnset($k): void { unset($this->v[$k]); } }');
}
require __DIR__ . '/../Blokbay/Blokbay.php';

$fails = 0;
$n = 0;
function check(bool $cond, string $msg): void
{
    global $fails, $n;
    $n++;
    echo ($cond ? 'ok   ' : 'FAIL ') . $msg . PHP_EOL;
    if (!$cond) {
        $fails++;
    }
}

// Amounts and currencies.
check(Blokbay_FossbillingClient::amount(49.9, 'USD') === '49.90', 'USD amount with 2 decimals');
check(Blokbay_FossbillingClient::amount('25000.4', 'JPY') === '25000', 'JPY amount without decimals');
check(Blokbay_FossbillingClient::supported('eur') && !Blokbay_FossbillingClient::supported('BRL'), 'supported currencies');
check(Blokbay_FossbillingClient::sameAmount('49.9', '49.90', 'USD') && !Blokbay_FossbillingClient::sameAmount('49.89', '49.90', 'USD'), 'amount comparison in minor units');

// Signature: t=<unix>,v1=<HMAC-SHA256 of "<t>.<body>">.
$secret = 'whsec_' . str_repeat('a', 48);
$body = '{"id":"evt_1","type":"payment.paid","data":{"id":"gp_abcdef123"}}';
$t = 1800000000;
$sig = 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $body, $secret);
check(Blokbay_FossbillingClient::verifySignature($body, $sig, $secret, $t + 10), 'valid signature accepted');
check(!Blokbay_FossbillingClient::verifySignature($body . ' ', $sig, $secret, $t + 10), 'changed body refused');
check(!Blokbay_FossbillingClient::verifySignature($body, $sig, 'whsec_other', $t + 10), 'other secret refused');
check(!Blokbay_FossbillingClient::verifySignature($body, $sig, $secret, $t + 301), 'signature older than 5 minutes refused');
check(!Blokbay_FossbillingClient::verifySignature($body, '', $secret, $t), 'missing header refused');
check(!Blokbay_FossbillingClient::verifySignature($body, 't=abc,v1=00', $secret, $t), 'malformed header refused');

// API client through a transport stub.
$calls = [];
$transport = function (string $method, string $url, array $headers, ?string $b) use (&$calls): array {
    $calls[] = compact('method', 'url', 'headers', 'b');
    if ($method === 'POST') {
        return ['code' => 201, 'body' => json_encode(['id' => 'gp_abc123xyz', 'url' => 'https://blokbay.com/pay/gp_abc123xyz', 'status' => 'pending'])];
    }

    return ['code' => 200, 'body' => json_encode(['id' => 'gp_abc123xyz', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'USD'])];
};
$client = new Blokbay_FossbillingClient('sk_live_x', '', $transport);
$res = $client->createPayment(['amount' => '49.90'], 'key-1');
check($res['id'] === 'gp_abc123xyz' && $res['_code'] === 201, 'createPayment returns the payment');
check($calls[0]['url'] === 'https://blokbay.com/api/v1/payments' && $calls[0]['headers']['Authorization'] === 'Bearer sk_live_x' && $calls[0]['headers']['Idempotency-Key'] === 'key-1', 'POST /api/v1/payments with key and Idempotency-Key');
check(!isset($calls[0]['headers']['Origin']), 'no Origin header (server-side call)');
check($client->getPayment('gp_abc123xyz')['status'] === 'paid' && $calls[1]['url'] === 'https://blokbay.com/api/v1/payments/gp_abc123xyz', 'getPayment reads the payment');
check($client->getPayment('../../x')['error'] === 'bad_id' && count($calls) === 2, 'bad payment id never sent');
$broken = new Blokbay_FossbillingClient('sk', 'https://api.example/', fn () => ['code' => 502, 'body' => '<html>']);
check($broken->getPayment('gp_abc123xyz') === ['error' => 'bad_response', '_code' => 502], 'non-JSON answer reported as bad_response');

// References of this site only.
$ref = Payment_Adapter_Blokbay::reference(42);
check((bool) preg_match('/^fossbilling:[a-f0-9]{8}:42$/', $ref), 'reference format ' . $ref);
check(Payment_Adapter_Blokbay::invoiceIdFromReference($ref) === 42, 'invoice id read back from the reference');
check(Payment_Adapter_Blokbay::invoiceIdFromReference('fossbilling:00000000:42') === 0, 'reference of another site ignored');
check(Payment_Adapter_Blokbay::invoiceIdFromReference('42') === 0 && Payment_Adapter_Blokbay::invoiceIdFromReference('fossbilling:' . Payment_Adapter_Blokbay::siteTag() . ':0') === 0, 'other references ignored');

// Configuration.
$cfg = Payment_Adapter_Blokbay::getConfig();
check($cfg['supports_one_time_payments'] === true && $cfg['supports_subscriptions'] === false, 'one-time payments only');
check(Payment_Adapter_Blokbay::getSecretFields() === ['secret_key', 'webhook_secret'], 'secret fields hidden in the admin area');
try {
    new Payment_Adapter_Blokbay([]);
    check(false, 'missing secret key refused');
} catch (Payment_Exception $e) {
    check($e->getCode() === 4001, 'missing secret key refused');
}
$manifest = json_decode((string) file_get_contents(__DIR__ . '/../Blokbay/manifest.json'), true);
check($manifest['manifest_version'] === 1 && $manifest['type'] === 'payment-gateway' && $manifest['id'] === 'blokbay' && strlen($manifest['description']) <= 500, 'manifest.json for the extension directory');

// One-click connection box (runs in the administrator's browser on the gateway page).
$box = Payment_Adapter_Blokbay::getConfig()['description'];
check(str_contains($box, 'id="blokbay-connect-button"') && str_contains($box, 'id="blokbay-express"') && str_contains($box, '<script>'), 'gateway page: "Connect with Blokbay" box with its script');
check(str_contains($box, '&quot;platform&quot;:&quot;fossbilling&quot;') && str_contains($box, '#gateway_callback') && str_contains($box, 'Manual setup'), 'box settings: platform, webhook from the IPN callback field, manual setup text');
check(!preg_match('/sk_live_[0-9a-f]{48}|whsec_[0-9a-f]{16}/', $box) && !preg_match('/<input[^>]*id="blokbay-express-(wallet|email)"[^>]*\sname=/', $box), 'box: no keys, express fields without name');
$it = (new Blokbay_FossbillingConnect('', 'it_IT'))->browserBox(['platform' => 'fossbilling', 'fields' => ['secret_key' => 'secret_key', 'webhook_secret' => 'webhook_secret']]);
check(str_contains($it, 'Collegato a Blokbay') || str_contains($it, 'Connesso a Blokbay'), 'box translated (Italian)');

echo PHP_EOL . ($fails ? "$fails of $n FAILED" : "all $n tests passed") . PHP_EOL;
exit($fails ? 1 : 0);
