<?php
// Caravel Pay gateway for Blesta: English texts.
$lang['CaravelPay.name'] = 'Caravel Pay';
$lang['CaravelPay.description'] = 'Card, Apple Pay and Google Pay. Payouts in USDC on Polygon, minus the 2% Caravel fee.';

$lang['CaravelPay.meta.payout_wallet'] = 'Payout wallet';
$lang['CaravelPay.meta.payout_wallet_note'] = 'Your Polygon address, starting with 0x. Every payout is sent here. Saving connects Blesta to Caravel Pay; saving a new wallet connects again (orders already started finish on the old wallet).';
$lang['CaravelPay.meta.fee_mode'] = 'Who pays the fees';
$lang['CaravelPay.meta.test_mode'] = 'Test mode (test checkouts, no real payment)';
$lang['CaravelPay.meta.test_mode_note'] = 'The payment page shows a test panel instead of payment options, and Blesta gets the same signed webhooks, marked as test. A test checkout never records a payment. While this is on, only staff logged in to this Blesta in the same browser can pay with Caravel Pay; clients see a note. Turn it off before taking real payments.';
$lang['CaravelPay.meta.fee_mode_note'] = 'Seller pays everything: your client pays the invoice total, and the card provider\'s fee and the 2% Caravel fee come off what you receive. Split: the card provider\'s fee is added to your client\'s total, and you pay the 2% Caravel fee. Buyer pays everything: the 2% Caravel fee is added to your client\'s total too, so you receive the full invoice total. Card surcharges are restricted in some countries (for example on consumer cards in the EU and the UK): check your local rules before passing fees on.';
$lang['CaravelPay.meta.currencies_note'] = 'Tick the currencies you invoice in under "Accepted currencies". Invoices that aren\'t in US dollars are converted at the exchange rate of the moment your client opens the payment page: they are charged in US dollars and you are paid in USDC. The payment is recorded in the invoice\'s own currency.';
$lang['CaravelPay.meta.reconnect'] = 'Reconnect on save';
$lang['CaravelPay.meta.reconnect_note'] = 'Get new credentials for the same wallet, for example if the status below says they were rejected.';
$lang['CaravelPay.meta.status'] = 'Connection';
$lang['CaravelPay.meta.webhook'] = 'Webhook URL (must accept POST requests from outside):';

$lang['CaravelPay.!error.payout_wallet.valid'] = 'Enter a Polygon address that starts with 0x.';
$lang['CaravelPay.!error.connect'] = 'Connecting to Caravel Pay failed: %1$s (%2$s). %3$s';

$lang['CaravelPay.buildprocess.submit'] = 'Pay with card, Apple Pay or Google Pay';
$lang['CaravelPay.buildprocess.note'] = 'You will be sent to the secure Caravel Pay checkout.';
$lang['CaravelPay.!error.not_completed'] = 'The payment was not completed. You can pay the invoice again from your account.';
