<?php
/**
 * Blesta invoices for the connector. The order_id names the client and the invoice amounts:
 * "bl<client>c<invoice>x<cents>.<invoice>x<cents>-<total cents>-<attempt>" (InvoiceReference), so the
 * webhook can rebuild Blesta's transaction from the verified checkout alone.
 */
use CaravelPay\Connector\Checkout;
use CaravelPay\Connector\Decision;
use CaravelPay\Connector\InvoiceAdapter;
use CaravelPay\Connector\Messages;
use CaravelPay\Connector\Money;

class CaravelPayBlestaInvoices extends InvoiceAdapter
{
    /** @var callable invoice id -> client id or null */
    private $lookup;
    /** @var Messages */
    private $messages;
    /** @var array|null The transaction validate() returns. */
    public $transaction;

    /**
     * @param callable $lookup   Invoice id -> client id (null when the invoice doesn't exist).
     * @param Messages $messages Texts.
     */
    public function __construct($lookup, Messages $messages)
    {
        parent::__construct('bl');
        $this->lookup = $lookup;
        $this->messages = $messages;
    }

    /**
     * @param int   $clientId       Client.
     * @param array $invoiceAmounts [['id' => …, 'amount' => …], …]
     * @return string|null Base, or null when it doesn't fit (too many invoices at once).
     */
    public static function base($clientId, array $invoiceAmounts)
    {
        $parts = [];
        foreach ($invoiceAmounts as $item) {
            $cents = Money::cents(isset($item['amount']) ? $item['amount'] : null);
            if (!isset($item['id']) || (int) $item['id'] <= 0 || null === $cents) {
                return null;
            }
            $parts[] = (int) $item['id'] . 'x' . $cents;
        }
        $base = 'bl' . (int) $clientId . 'c' . implode('.', $parts);
        return strlen($base) <= 100 && (int) $clientId > 0 ? $base : null;
    }

    /**
     * @param string $base Base.
     * @return array|null {client_id, invoices: [[id, amount]]}
     */
    public static function decode($base)
    {
        if (!preg_match('/^bl([0-9]+)c((?:[0-9]+x[0-9]+)(?:\.[0-9]+x[0-9]+)*)?$/D', (string) $base, $m)) {
            return null;
        }
        $invoices = [];
        if (isset($m[2]) && '' !== $m[2]) {
            foreach (explode('.', $m[2]) as $part) {
                list($id, $cents) = explode('x', $part);
                $invoices[] = ['id' => (int) $id, 'amount' => Money::fromCents($cents)];
            }
        }
        return ['client_id' => (int) $m[1], 'invoices' => $invoices];
    }

    protected function invoiceExists(array $reference)
    {
        $decoded = self::decode($reference['base']);
        if (null === $decoded || $decoded['client_id'] <= 0) {
            return false;
        }
        foreach ($decoded['invoices'] as $invoice) {
            if (call_user_func($this->lookup, $invoice['id']) !== $decoded['client_id']) {
                return false;
            }
        }
        return true;
    }

    /**
     * The Blesta transaction for a checkout's current status, or null when none should be recorded.
     *
     * @param Checkout $checkout Verified checkout.
     * @return array|null
     */
    public function transactionFor(Checkout $checkout)
    {
        if ($checkout->isTest()) {
            return null;
        }
        $reference = CaravelPay\Connector\InvoiceReference::parse($checkout->orderId(), 'bl');
        $decoded = null !== $reference ? self::decode($reference['base']) : null;
        if (null === $decoded) {
            return null;
        }
        $status = $checkout->status();
        $statusMap = ['paid' => 'approved', 'underpaid' => 'pending', 'review' => 'pending', 'confirming' => 'pending'];
        if (!isset($statusMap[$status])) {
            return null;
        }
        return [
            'client_id' => $decoded['client_id'],
            // The invoice's own amount and currency, as the checkout was created with them. A checkout in another
            // currency was charged in US dollars; Blesta's books stay in the invoice currency.
            'amount' => $checkout->amount(),
            'currency' => $checkout->currency(),
            'status' => $statusMap[$status],
            'reference_id' => '' !== $checkout->txHash() ? $checkout->txHash() : null,
            'transaction_id' => $checkout->id(),
            'parent_transaction_id' => null,
            'invoices' => 'approved' === $statusMap[$status] ? $decoded['invoices'] : [],
        ];
    }

    protected function paid(array $reference, Checkout $checkout, Decision $decision)
    {
        $this->transaction = $this->transactionFor($checkout);
        return null !== $this->transaction;
    }

    protected function held(array $reference, Checkout $checkout, Decision $decision)
    {
        $this->transaction = $this->transactionFor($checkout);
        return true;
    }

    protected function expired(array $reference, Checkout $checkout, Decision $decision)
    {
        $this->transaction = null;
        return true;
    }

    protected function noted(array $reference, Checkout $checkout, Decision $decision)
    {
        $this->transaction = null;
        return true;
    }
}
