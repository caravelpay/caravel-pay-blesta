<?php
/**
 * Caravel Pay non-merchant gateway for Blesta 5.
 *
 * Saving the settings connects Blesta (POST /v1/connect); the invoice payment page shows a button to
 * the hosted Caravel Pay checkout; webhooks arrive at the gateway callback URL, are verified, the
 * checkout is re-read with the signed API, and only then is a transaction recorded:
 *
 * | Checkout status   | Blesta transaction (transaction id = checkout id, reference id = payout tx) |
 * |-------------------|------------------------------------------------------------------------------|
 * | paid              | approved, applied to the invoice(s)                                          |
 * | underpaid, review | pending (never applied)                                                      |
 * | expired           | none (the invoice stays unpaid)                                              |
 *
 * Invoices go to Caravel Pay in their own currency (the currencies ticked for this gateway). Anything but US
 * dollars is converted once, when the checkout is created; the client is charged in US dollars and the
 * transaction is recorded in the invoice's currency, from the checkout's status.
 */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'caravel-connector' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'blesta' . DIRECTORY_SEPARATOR . 'CaravelPayBlestaInvoices.php';

use CaravelPay\Connector\ArrayKeyValue;
use CaravelPay\Connector\ConnectInput;
use CaravelPay\Connector\Connection;
use CaravelPay\Connector\InvoiceCheckoutStarter;
use CaravelPay\Connector\InvoiceReference;
use CaravelPay\Connector\Messages;
use CaravelPay\Connector\NullEventLog;
use CaravelPay\Connector\SdkApi;
use CaravelPay\Connector\Urls;
use CaravelPay\Connector\WebhookProcessor;

class CaravelPay extends NonmerchantGateway
{
    const VERSION = '1.2.5';
    /** Meta keys the connector keeps (credentials, connection, status). */
    const CONNECTOR_KEYS = ['merchant_id', 'secret', 'retired_credentials', 'connection', 'merchant_state', 'connect_error'];

    /** @var array */
    private $meta = [];
    /** @var object|null Blesta's Invoices model, loaded on demand */
    public $Invoices;
    /** @var object|null Blesta's GatewayManager model, loaded on demand */
    public $GatewayManager;
    /** @var object|null Blesta's Html helper, loaded on demand */
    public $Html;
    /** @var object|null Blesta's Form helper, loaded on demand */
    public $Form;
    /** @var CaravelPay\Connector\Api|null tests inject a fake */
    public static $api;
    /** @var callable|null tests inject a clock */
    public static $clock;
    /** @var callable|null tests inject the invoice lookup */
    public static $invoiceLookup;
    /** @var int HTTP status of the last webhook answer */
    public static $lastStatus = 0;

    public function __construct()
    {
        $this->loadConfig(dirname(__FILE__) . DS . 'config.json');
        Loader::loadComponents($this, ['Input']);
        Language::loadLang('caravel_pay', null, dirname(__FILE__) . DS . 'language' . DS);
    }

    public function setCurrency($currency)
    {
        $this->currency = $currency;
    }

    /** Test mode (1.2.3): new checkouts are test checkouts (no real payment). */
    public function testMode()
    {
        return isset($this->meta['test_mode']) && '1' === (string) $this->meta['test_mode'];
    }

    /** Test mode: a staff member is logged in in this browser (Blesta keeps blesta_staff_id in the shared session). */
    public static function isStaff()
    {
        if (defined('CARAVEL_PAY_TESTING') && isset($GLOBALS['caravel_staff'])) {
            return (bool) $GLOBALS['caravel_staff'];
        }
        return isset($_SESSION['blesta_staff_id']) && (int) $_SESSION['blesta_staff_id'] > 0;
    }

    public function setMeta(?array $meta = null)
    {
        $this->meta = (array) $meta;
    }

    public function getSettings(?array $meta = null)
    {
        $meta = (array) $meta;
        $this->view = $this->makeView('settings', 'default', str_replace(ROOTWEBDIR, '', dirname(__FILE__) . DS));
        Loader::loadHelpers($this, ['Form', 'Html']);
        $connection = $this->connection($meta);
        $messages = new Messages();
        $view = $connection->statusView();
        $this->view->set('meta', array_diff_key($meta, array_flip(self::CONNECTOR_KEYS)));
        $this->view->set('status', ['label' => $messages->render($view['label']), 'detail' => $messages->pair($view['detail']), 'hint' => $messages->pair($view['hint'])]);
        $this->view->set('webhook_url', $this->callbackUrl());
        // Who pays the fees: the three options, and the saved one (anything else is the default).
        $this->view->set('fee_modes', $messages->feeOptions());
        $this->view->set('fee_mode', \CaravelPay\FeeMode::normalize(isset($meta['fee_mode']) ? $meta['fee_mode'] : null));
        $this->view->set('test_mode', isset($meta['test_mode']) && '1' === (string) $meta['test_mode']);
        return $this->view->fetch();
    }

    public function editSettings(array $meta)
    {
        foreach (self::CONNECTOR_KEYS as $key) {
            unset($meta[$key]);
        }
        $stored = $this->persistedConnectorMeta();
        $wallet = trim(isset($meta['payout_wallet']) ? (string) $meta['payout_wallet'] : '');
        $meta['payout_wallet'] = $wallet;
        // Who pays the fees: one of the three modes; anything else (or nothing posted) is the default.
        $meta['fee_mode'] = \CaravelPay\FeeMode::normalize(isset($meta['fee_mode']) ? $meta['fee_mode'] : null);
        // Test mode (1.2.3): test checkouts, shown only to staff logged in to this Blesta (no real payment).
        $meta['test_mode'] = isset($meta['test_mode']) && '1' === (string) $meta['test_mode'] ? '1' : '0';
        $rules = ['payout_wallet' => ['valid' => [
            'rule' => function ($value) {
                return null !== Urls::address((string) $value);
            },
            'message' => Language::_('CaravelPay.!error.payout_wallet.valid', true),
        ]]];
        $this->Input->setRules($rules);
        if (!$this->Input->validates($meta)) {
            return array_merge($meta, $stored);
        }
        $reconnect = !empty($meta['reconnect']);
        unset($meta['reconnect']);
        $kv = new ArrayKeyValue($stored);
        $connection = $this->connectionFor($kv);
        $result = $connection->afterSave($wallet, $reconnect, new ConnectInput($this->siteUrl(), '', 'blesta', self::VERSION));
        if ('failed' === $result['result']) {
            $error = $result['error'];
            $this->Input->setErrors(['payout_wallet' => ['connect' => Language::_('CaravelPay.!error.connect', true, $error->getMessage(), $error->errorCode(), (new Messages())->render(Connection::hintKey($error->errorCode(), $error->param())))]]);
            return array_merge($meta, $stored);
        }
        $merged = array_merge($meta, $kv->all());
        $this->meta = $merged;
        return $merged;
    }

    public function encryptableFields()
    {
        return ['secret', 'retired_credentials'];
    }

    /**
     * The payment button: create (or resume) the checkout for these invoices and link to it.
     */
    public function buildProcess(array $contact_info, $amount, ?array $invoice_amounts = null, ?array $options = null)
    {
        // Initialize the view before loading helpers so Blesta's Loader attaches Html/Form to $this->view.
        $this->view = $this->makeView('process', 'default', str_replace(ROOTWEBDIR, '', dirname(__FILE__) . DS));
        Loader::loadHelpers($this, ['Form', 'Html']);
        $clientId = (int) (isset($contact_info['client_id']) ? $contact_info['client_id'] : 0);
        $base = CaravelPayBlestaInvoices::base($clientId, (array) $invoice_amounts);
        $messages = new Messages();
        $returnUrl = isset($options['return_url']) ? (string) $options['return_url'] : $this->callbackUrl();
        if (null === $base) {
            $this->view->set('error', $messages->render('start.too_many_invoices'));
            return $this->view->fetch();
        }
        // The amount due in the invoice's own currency, two decimals (it names the amount in the order_id).
        $due = CaravelPay\Connector\Money::usd($amount);
        $returnUrl .= (false === strpos($returnUrl, '?') ? '?' : '&') . 'caravel_ref=' . rawurlencode($base . '-' . (string) CaravelPay\Connector\Money::cents($due));
        $connection = $this->connection($this->meta);
        $feeMode = isset($this->meta['fee_mode']) ? $this->meta['fee_mode'] : null;
        if ($this->testMode() && !self::isStaff()) {
            // Test mode: a client never reaches a test checkout.
            $this->view->set('error', 'This payment method is not available yet.');
            return $this->view->fetch();
        }
        $result = (new InvoiceCheckoutStarter($connection))->withFeeMode($feeMode)->withTestMode($this->testMode())
            ->start($base, $due, (string) $this->currency, $returnUrl, $returnUrl, $this->callbackUrl() . '?client_id=' . $clientId);
        if ($result->ok()) {
            $this->view->set('checkout_url', $result->redirect);
            // An invoice that isn't in US dollars: say what the client is charged, before they leave.
            $this->view->set('currency_notice', CaravelPay\Connector\CurrencyNotice::forCheckout($result->checkout));
            // When fees are passed to the buyer, say so next to the button (the hosted page repeats it).
            $this->view->set('fee_notice', $messages->feeNotice($result->checkout ? $result->checkout->feeMode() : $feeMode));
        } else {
            $this->view->set('error', $messages->render($result->error));
        }
        return $this->view->fetch();
    }

    /**
     * Webhook (Blesta calls this for requests to the gateway callback URL): verify, re-fetch, then
     * return the transaction to record, or nothing. Non-2xx outcomes set the HTTP status, so
     * Caravel Pay retries.
     */
    public function validate(array $get, array $post)
    {
        $invoices = $this->invoices();
        $processor = (new WebhookProcessor($this->connection($this->meta), $invoices, new NullEventLog(), new Messages(), [$this->callbackUrl(), $this->callbackUrl() . '?client_id=' . (int) (isset($get['client_id']) ? $get['client_id'] : 0)]))
            ->withTestMode($this->testMode());
        $body = self::rawBody();
        $response = $processor->handle($body, $_SERVER, isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET');
        try {
            $this->log(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : $this->callbackUrl(), $response->json(), 'output', $response->status < 300);
        } catch (\Throwable $e) {
            // Never fail a webhook acknowledgement if Blesta's gateway log rejects the entry.
        }
        self::$lastStatus = $response->status;
        if (!headers_sent()) {
            http_response_code($response->status);
        }
        return $response->status < 300 ? $invoices->transaction : null;
    }

    /**
     * The buyer is back (Blesta's "payment received" page): read the newest checkout of these
     * invoices with the signed API. Paid → approved (the webhook records the same transaction);
     * a payment in progress → pending; otherwise the payment wasn't completed.
     */
    public function success(array $get, array $post)
    {
        $ref = isset($get['caravel_ref']) ? (string) $get['caravel_ref'] : '';
        $parsed = preg_match('/^(bl[0-9]+c[0-9x.]*)-([0-9]{1,15})$/D', $ref, $m) ? ['base' => $m[1], 'amount' => CaravelPay\Connector\Money::fromCents($m[2])] : null;
        $connection = $this->connection($this->meta);
        $credentials = $connection->credentials();
        if (null === $parsed || null === $credentials) {
            $this->Input->setErrors(['payment' => ['not_completed' => Language::_('CaravelPay.!error.not_completed', true)]]);
            return null;
        }
        try {
            $checkout = InvoiceReference::latest($connection->api()->listCheckouts($credentials, 50), $parsed['base'], $parsed['amount']);
        } catch (CaravelPay\Connector\ApiException $e) {
            $checkout = null;
        }
        $transaction = null !== $checkout ? $this->invoices()->transactionFor($checkout) : null;
        if (null === $transaction) {
            $this->Input->setErrors(['payment' => ['not_completed' => Language::_('CaravelPay.!error.not_completed', true)]]);
            return null;
        }
        return $transaction;
    }

    public function capture($reference_id, $transaction_id, $amount, ?array $invoice_amounts = null)
    {
        $this->Input->setErrors($this->getCommonError('unsupported'));
    }

    public function void($reference_id, $transaction_id, $notes = null)
    {
        $this->Input->setErrors($this->getCommonError('unsupported'));
    }

    public function refund($reference_id, $transaction_id, $amount, $notes = null)
    {
        // Refunds are sent by the merchant from their own wallet; Caravel Pay has no refund API.
        $this->Input->setErrors($this->getCommonError('unsupported'));
    }

    // ---------------------------------------------------------------- helpers

    /** The gateway callback URL (validate()). */
    public function callbackUrl()
    {
        return Configure::get('Blesta.gw_callback_url') . Configure::get('Blesta.company_id') . '/caravel_pay/';
    }

    /** The site address sent with connect: the Blesta install the callback URL belongs to. */
    public function siteUrl()
    {
        $url = (string) Configure::get('Blesta.gw_callback_url');
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return $url;
        }
        $path = isset($parts['path']) ? preg_replace('#/callback/gw/?$#', '', $parts['path']) : '';
        return 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '') . rtrim((string) $path, '/');
    }

    private function connection(array $meta)
    {
        return $this->connectionFor(new ArrayKeyValue(array_intersect_key($meta, array_flip(self::CONNECTOR_KEYS))));
    }

    /**
     * Connector metadata persisted server-side, never taken from POSTed form fields.
     *
     * @return array<string, mixed>
     */
    private function persistedConnectorMeta()
    {
        $allowed = array_flip(self::CONNECTOR_KEYS);
        $fromMeta = array_intersect_key($this->meta, $allowed);
        if (!empty($fromMeta)) {
            return $fromMeta;
        }
        if (null === $this->GatewayManager) {
            try {
                Loader::loadModels($this, ['GatewayManager']);
            } catch (\Throwable $e) {
                return [];
            }
        }
        if (!is_object($this->GatewayManager)) {
            return [];
        }
        $companyId = Configure::get('Blesta.company_id');
        $raw = [];
        try {
            $gateway = null;
            if (is_callable([$this->GatewayManager, 'getInstalledNonmerchant'])) {
                $installed = $this->GatewayManager->getInstalledNonmerchant($companyId, 'caravel_pay');
                if (is_object($installed)) {
                    $gateway = $installed;
                } elseif (is_array($installed)) {
                    $first = reset($installed);
                    if (is_object($first)) {
                        $gateway = $first;
                    }
                }
            }
            if (!is_object($gateway) && is_callable([$this->GatewayManager, 'getByClass'])) {
                $found = $this->GatewayManager->getByClass('caravel_pay', $companyId);
                if (is_object($found)) {
                    $gateway = $found;
                } elseif (is_array($found)) {
                    $first = reset($found);
                    if (is_object($first)) {
                        $gateway = $first;
                    }
                }
            }
            if (is_object($gateway)) {
                if (isset($gateway->meta) && is_array($gateway->meta)) {
                    $raw = $gateway->meta;
                } elseif (isset($gateway->id) && is_callable([$this->GatewayManager, 'get'])) {
                    $full = $this->GatewayManager->get((int) $gateway->id);
                    if (is_object($full) && isset($full->meta) && is_array($full->meta)) {
                        $raw = $full->meta;
                    }
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        $stored = [];
        foreach ($raw as $key => $item) {
            if (is_object($item) && isset($item->key)) {
                $k = (string) $item->key;
                if (isset($allowed[$k])) {
                    $stored[$k] = isset($item->value) ? $item->value : '';
                }
            } elseif (is_string($key) && isset($allowed[$key])) {
                $stored[$key] = $item;
            }
        }
        return $stored;
    }

    private function connectionFor(ArrayKeyValue $kv)
    {
        $api = self::$api ?: new SdkApi(['api_base' => Urls::configuredApiBase(), 'user_agent' => 'CaravelPay-Blesta/' . self::VERSION]);
        return new Connection($kv, $api, new CaravelPayBlestaLog($this), self::$clock);
    }

    private function invoices()
    {
        $lookup = self::$invoiceLookup;
        if (null === $lookup) {
            Loader::loadModels($this, ['Invoices']);
            $model = $this->Invoices;
            $lookup = static function ($invoiceId) use ($model) {
                $invoice = $model->get((int) $invoiceId);
                return $invoice ? (int) $invoice->client_id : null;
            };
        }
        return new CaravelPayBlestaInvoices($lookup, new Messages());
    }

    /** @var string|null tests inject the request body */
    public static $rawBody;

    private static function rawBody()
    {
        return null !== self::$rawBody ? self::$rawBody : (string) file_get_contents('php://input');
    }

    /** NonmerchantGateway::log() for the connector's logger. */
    public function writeLog($message, $success)
    {
        try {
            $this->log(Urls::configuredApiBase(), (string) $message, 'output', (bool) $success);
        } catch (\Throwable $e) {
            // Blesta's Gateway::log() throws when gateway_id is unset (e.g. during editSettings()).
        }
    }
}

/** Connector log lines in Blesta's gateway log. */
class CaravelPayBlestaLog implements CaravelPay\Connector\Logger
{
    /** @var CaravelPay */
    private $gateway;

    public function __construct($gateway)
    {
        $this->gateway = $gateway;
    }

    public function info($message)
    {
        $this->gateway->writeLog($message, true);
    }

    public function warning($message)
    {
        $this->gateway->writeLog($message, false);
    }

    public function error($message)
    {
        $this->gateway->writeLog($message, false);
    }
}
