<?php

declare(strict_types=1);
/**
 * Blokbay payment gateway for FOSSBilling.
 *
 * Flow: the client chooses Blokbay on an invoice -> the adapter creates a payment with POST /api/v1/payments ->
 * the client pays in crypto (USDC, USDT, ETH, BTC, SOL...) on the Blokbay payment page, funds go straight to the
 * merchant's wallet -> Blokbay sends a signed payment.paid webhook to ipn.php?gateway_id=<id>, and the client comes
 * back through ipn.php with ?blokbay_payment=<id>. In both cases the payment is read again from the API before the
 * invoice is marked as paid, and it is recorded only once.
 *
 * @author  Blokbay <mail@blokbay.com>
 * @license Apache-2.0
 */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'BlokbayClient.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'BlokbayConnect.php';

class Payment_Adapter_Blokbay implements FOSSBilling\InjectionAwareInterface
{
    protected ?Pimple\Container $di = null;

    /** @var callable|null transport for the API client (tests only) */
    private $transport;

    public function __construct(private array $config, ?callable $transport = null)
    {
        $this->transport = $transport;
        if (empty($this->config['secret_key'])) {
            throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Blokbay', ':missing' => 'Secret key'], 4001);
        }
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function requiresManualApproval(): bool
    {
        return false;
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => self::connectBox(),
            'logo' => [
                'logo' => 'blokbay.png',
                'height' => '40px',
                'width' => '40px',
            ],
            'form' => [
                'secret_key' => [
                    'password',
                    [
                        'label' => 'Secret key (sk_live_...)',
                        'secret' => true,
                    ],
                ],
                'webhook_secret' => [
                    'password',
                    [
                        'label' => 'Webhook signing secret (whsec_...)',
                        'secret' => true,
                    ],
                ],
                'public_key' => [
                    'text',
                    [
                        'label' => 'Public key (pk_live_..., optional: webhooks from another Blokbay account are refused)',
                        'required' => false,
                    ],
                ],
                'api_url' => [
                    'text',
                    [
                        'label' => 'API address (leave empty for https://blokbay.com)',
                        'required' => false,
                    ],
                ],
            ],
        ];
    }

    /** Text of the gateway page (manual setup), shown under the "Connect with Blokbay" box. */
    public const MANUAL_TEXT = 'Accept crypto payments (USDC, USDT, ETH, BTC, SOL) with Blokbay. Non-custodial: funds go straight to your own wallet. '
        . 'Manual setup: the keys are in your Blokbay dashboard, section "Payments from your site". In the same section set the webhook URL to '
        . 'https://<your FOSSBilling address>/ipn.php?gateway_id=<ID of this gateway> (shown below as "IPN Callback URL") and copy the signing secret here. '
        . 'Invoice currencies: USD, EUR, GBP, CHF, JPY, CAD, AUD, SGD, HKD, AED.';

    /**
     * "Connect with Blokbay" box for the gateway page (HTML, rendered by FOSSBilling above the settings form). FOSSBilling has no admin
     * action for a payment adapter, so the connection runs in the administrator's browser (see Blokbay_FossbillingConnect::browserBox):
     * PKCE in JavaScript, return on this same page, keys written into the fields of this form and saved with "Update Gateway".
     */
    public static function connectBox(): string
    {
        $lang = 'en';
        try {
            if (class_exists('FOSSBilling\\i18n') && isset($GLOBALS['request']) && $GLOBALS['request'] instanceof Symfony\Component\HttpFoundation\Request) {
                $lang = (string) FOSSBilling\i18n::getActiveLocale($GLOBALS['request'], false);
            }
        } catch (Throwable) {
            $lang = 'en';
        }
        $core = new Blokbay_FossbillingConnect('', $lang);

        return $core->browserBox([
            'platform' => 'fossbilling',
            'fields' => ['secret_key' => 'secret_key', 'webhook_secret' => 'webhook_secret', 'public_key' => 'public_key', 'api_url' => 'api_url'],
            'webhook_selector' => '#gateway_callback',
            'connected' => null,
            'note' => Blokbay_FossbillingConnect::e(self::MANUAL_TEXT),
        ]);
    }

    public static function getSecretFields(): array
    {
        return ['secret_key', 'webhook_secret'];
    }

    public function client(): Blokbay_FossbillingClient
    {
        return new Blokbay_FossbillingClient((string) $this->config['secret_key'], (string) ($this->config['api_url'] ?? ''), $this->transport);
    }

    /** Short tag of this FOSSBilling installation, so payments of another site on the same Blokbay account are never applied here. */
    public static function siteTag(): string
    {
        return substr(hash('sha256', defined('SYSTEM_URL') ? (string) SYSTEM_URL : 'fossbilling'), 0, 8);
    }

    public static function reference(int $invoiceId): string
    {
        return 'fossbilling:' . self::siteTag() . ':' . $invoiceId;
    }

    /** Invoice id from a payment reference of this site, or 0. */
    public static function invoiceIdFromReference(string $reference): int
    {
        if (preg_match('/^fossbilling:([a-f0-9]{8}):([1-9]\d{0,18})$/', $reference, $m) && hash_equals(self::siteTag(), $m[1])) {
            return (int) $m[2];
        }

        return 0;
    }

    public function getHtml($api_admin, $invoice_id, $subscription): string
    {
        $invoiceModel = $this->di['db']->getExistingModelById('Invoice', (int) $invoice_id, 'Invoice not found');
        $invoiceService = $this->di['mod_service']('Invoice');
        $invoice = $invoiceService->toApiArray($invoiceModel, true);
        $currency = strtoupper((string) $invoiceModel->currency);

        if ($invoiceModel->status === Model_Invoice::STATUS_PAID) {
            return $this->message(__trans('This invoice is already paid.'));
        }
        if (!Blokbay_FossbillingClient::supported($currency)) {
            return $this->message(__trans('Blokbay accepts invoices in USD, EUR, GBP, CHF, JPY, CAD, AUD, SGD, HKD and AED only.'));
        }

        $amount = Blokbay_FossbillingClient::amount($invoiceService->getTotalWithTax($invoiceModel), $currency);
        $email = (string) ($invoice['buyer']['email'] ?? '');
        $data = [
            'amount' => $amount,
            'currency' => $currency,
            'reference' => self::reference((int) $invoiceModel->id),
            'description' => mb_substr('Invoice ' . ($invoice['serie_nr'] ?? $invoiceModel->id), 0, 200),
            'url_success' => (string) ($this->config['redirect_url'] ?? $this->config['return_url'] ?? ''),
            'url_cancel' => (string) ($this->config['invoice_url'] ?? $this->config['cancel_url'] ?? ''),
        ];
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $data['customer_email'] = $email;
        }

        // Same key for the same invoice, amount and day: a double click or a page reload reuses the payment (valid 24 hours).
        $key = 'fb-' . self::siteTag() . '-' . (int) $invoiceModel->id . '-' . $amount . '-' . $currency . '-' . gmdate('Ymd');
        $res = $this->client()->createPayment($data, $key);
        $url = is_string($res['url'] ?? null) ? $res['url'] : '';

        if (empty($res['id']) || !is_string($res['id']) || !preg_match('#^https?://#i', $url)) {
            $this->log('Blokbay: payment not created for invoice ' . $invoiceModel->id . ' (' . (is_string($res['error'] ?? null) ? $res['error'] : 'error') . ', HTTP ' . (int) ($res['_code'] ?? 0) . ')');

            return $this->message(__trans('The crypto payment could not be started. Please try again in a few minutes.'));
        }

        $href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<p><a class="btn btn-primary" href="' . $href . '" rel="noopener">' . htmlspecialchars(__trans('Pay with crypto'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a></p>';
        if (!empty($this->config['auto_redirect'])) {
            $html .= '<script>window.location.href = ' . json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) . ';</script>';
        }

        return $html;
    }

    public function processTransaction($api_admin, $id, $data, $gateway_id): void
    {
        $tx = $this->di['db']->getExistingModelById('Transaction', (int) $id);
        $raw = (string) ($data['http_raw_post_data'] ?? '');
        $event = $raw !== '' ? json_decode($raw, true) : null;

        if (is_array($event) && isset($event['type'])) {
            // Signed webhook from Blokbay.
            $server = is_array($data['server'] ?? null) ? $data['server'] : [];
            $signature = (string) ($server['HTTP_BLOKBAY_SIGNATURE'] ?? '');
            if (!Blokbay_FossbillingClient::verifySignature($raw, $signature, (string) ($this->config['webhook_secret'] ?? ''))) {
                throw new Payment_Exception('Invalid Blokbay webhook signature', null, 401);
            }
            $pk = trim((string) ($this->config['public_key'] ?? ''));
            if ($pk !== '' && ($event['account'] ?? null) !== $pk) {
                throw new Payment_Exception('Blokbay webhook from another account', null, 400);
            }
            if ($event['type'] !== 'payment.paid') {
                $this->done($tx, 'Blokbay event ' . substr((string) $event['type'], 0, 40) . ' (nothing to do)');

                return;
            }
            $paymentId = (string) ($event['data']['id'] ?? '');
        } else {
            // The client is back from the payment page.
            $paymentId = (string) ($data['get']['blokbay_payment'] ?? '');
        }

        if (!Blokbay_FossbillingClient::isPaymentId($paymentId)) {
            throw new Payment_Exception('Blokbay payment id is missing', null, 400);
        }

        // Never trust the request: the payment is read again from the API with the secret key.
        $payment = $this->client()->getPayment($paymentId);
        if (($payment['id'] ?? null) !== $paymentId || !isset($payment['status'])) {
            // 503: Blokbay delivers the webhook again later.
            throw new Payment_Exception('Blokbay payment could not be read (HTTP :code)', [':code' => (int) ($payment['_code'] ?? 0)], 503);
        }

        $invoiceId = self::invoiceIdFromReference((string) ($payment['reference'] ?? ''));
        if ($invoiceId === 0) {
            throw new Payment_Exception('Blokbay payment does not belong to an invoice of this site');
        }
        if (!empty($tx->invoice_id) && (int) $tx->invoice_id !== $invoiceId) {
            throw new Payment_Exception('Blokbay payment belongs to another invoice');
        }

        if ($payment['status'] !== 'paid') {
            $this->done($tx, 'Blokbay payment ' . $paymentId . ' is ' . substr((string) $payment['status'], 0, 20) . ': waiting for the paid webhook', $invoiceId);

            return;
        }

        $this->withLock($paymentId, (int) $gateway_id, fn () => $this->applyPaid($tx, $payment, $invoiceId));
    }

    private function applyPaid(Model_Transaction $tx, array $payment, int $invoiceId): void
    {
        $db = $this->di['db'];
        $invoiceService = $this->di['mod_service']('Invoice');
        $invoice = $db->getExistingModelById('Invoice', $invoiceId, 'Invoice not found');
        $paymentId = (string) $payment['id'];

        $existing = $db->findOne(
            'Transaction',
            'txn_id = :txn AND gateway_id = :gw AND id != :id AND status = :st',
            [':txn' => $paymentId, ':gw' => $tx->gateway_id, ':id' => $tx->id, ':st' => Model_Transaction::STATUS_PROCESSED]
        );
        if ($existing instanceof Model_Transaction) {
            $this->done($tx, 'Blokbay payment ' . $paymentId . ' already recorded in transaction #' . $existing->id, $invoiceId);

            return;
        }

        $currency = strtoupper((string) ($payment['currency'] ?? ''));
        if ($currency !== strtoupper((string) $invoice->currency)) {
            throw new Payment_Exception('Blokbay payment currency does not match the invoice currency');
        }
        $amount = (string) ($payment['amount'] ?? '');

        if ($invoice->status === Model_Invoice::STATUS_PAID) {
            $this->done($tx, 'Invoice already paid; Blokbay payment ' . $paymentId . ' not applied again', $invoiceId);

            return;
        }

        $invoiceService->validatePaymentAmount((float) $amount, $invoiceService->getTotalWithTax($invoice));

        $transactionService = $this->di['mod_service']('Invoice', 'Transaction');
        if (!$transactionService->claimForProcessing((int) $tx->id)) {
            return;
        }
        $tx = $db->getExistingModelById('Transaction', (int) $tx->id);

        $tx->invoice_id = $invoiceId;
        $tx->txn_id = $paymentId;
        $tx->txn_status = 'paid';
        $tx->amount = $amount;
        $tx->currency = $currency;
        $tx->type = Payment_Transaction::TXTYPE_PAYMENT;
        $tx->note = mb_substr('Blokbay ' . ($payment['coin'] ?? '') . ' on ' . ($payment['network'] ?? '') . (!empty($payment['tx']) ? ', tx ' . $payment['tx'] : ''), 0, 250);
        $db->store($tx);

        $client = $db->getExistingModelById('Client', $invoice->client_id);
        $this->di['mod_service']('client')->addFunds($client, $amount, 'Blokbay payment ' . $paymentId, [
            'amount' => $amount,
            'description' => 'Blokbay payment ' . $paymentId,
            'type' => 'transaction',
            'rel_id' => $tx->id,
        ]);

        if ($invoiceService->isInvoiceTypeDeposit($invoice)) {
            $invoiceService->markAsPaid($invoice);
        } else {
            if (!$invoice->approved) {
                $invoiceService->approveInvoice($invoice, ['use_credits' => false]);
            }
            $invoiceService->payInvoiceWithCredits($invoice);
        }

        $tx->status = Model_Transaction::STATUS_PROCESSED;
        $tx->error = null;
        $tx->error_code = null;
        $tx->updated_at = date('Y-m-d H:i:s');
        $db->store($tx);
    }

    /** Ends a transaction that moves no money (ping, expired event, payment still pending, duplicate). */
    private function done(Model_Transaction $tx, string $note, int $invoiceId = 0): void
    {
        if ($invoiceId > 0 && empty($tx->invoice_id)) {
            $tx->invoice_id = $invoiceId;
        }
        $tx->status = Model_Transaction::STATUS_PROCESSED;
        $tx->note = mb_substr($note, 0, 250);
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    /** The webhook and the client's return can arrive at the same time: one at a time per payment. */
    private function withLock(string $paymentId, int $gatewayId, callable $callback): void
    {
        if (!isset($this->di['dbal'])) {
            $callback();

            return;
        }
        $lock = 'fb:blokbay:' . substr(hash('sha256', $gatewayId . ':' . $paymentId), 0, 50);
        if ((int) $this->di['dbal']->fetchOne('SELECT GET_LOCK(:l, 10)', ['l' => $lock]) !== 1) {
            throw new Payment_Exception('Timed out waiting to process this Blokbay payment', null, 503);
        }

        try {
            $callback();
        } finally {
            $this->di['dbal']->fetchOne('SELECT RELEASE_LOCK(:l)', ['l' => $lock]);
        }
    }

    private function message(string $text): string
    {
        return '<p>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
    }

    private function log(string $text): void
    {
        if (isset($this->di['logger'])) {
            $this->di['logger']->setChannel('billing')->error($text);
        }
    }
}
