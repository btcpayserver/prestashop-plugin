<?php

namespace BTCPay\Invoice;

use BTCPay\Constants;
use BTCPay\Entity\BitcoinPayment;
use BTCPay\Exception\OrderCreationBusyException;
use BTCPay\Factory\CustomerMessage;
use BTCPay\Repository\OrderInvoicePaymentLinker;
use BTCPay\Repository\OrderPaymentRepository;
use BTCPay\Server\Client;
use BTCPayServer\Result\Invoice;
use PrestaShop\PrestaShop\Adapter\Configuration;

if (!\defined('_PS_VERSION_')) {
	exit;
}

class Processor
{
	private const ORDER_CREATION_LOCK_TIMEOUT_SECONDS = 10;

	/**
	 * @var \BTCPay
	 */
	private $module;

	/**
	 * @var \Context
	 */
	private $context;

	/**
	 * @var Client
	 */
	private $client;

	/**
	 * @var Configuration
	 */
	private $configuration;

	public function __construct(\BTCPay $module, \Context $context, Configuration $configuration, Client $client)
	{
		$this->module        = $module;
		$this->context       = $context;
		$this->configuration = $configuration;
		$this->client        = $client;
	}

	public function invoiceSettled(BitcoinPayment $bitcoinPayment): void
	{
		// Serialize the complete read/modify/write sequence, not just order creation.
		$cartId = $bitcoinPayment->getCartId();
		if (false === $this->acquireOrderCreationLock($cartId)) {
			throw new OrderCreationBusyException('Invoice processing is busy; retry delivery.');
		}
		try {
			$this->invoiceSettledUnlocked($bitcoinPayment);
		} finally {
			$this->releaseOrderCreationLock($cartId);
		}
	}

	public function invoiceFailed(BitcoinPayment $bitcoinPayment): void
	{
		// Serialize the complete read/modify/write sequence, not just order creation.
		$cartId = $bitcoinPayment->getCartId();
		if (false === $this->acquireOrderCreationLock($cartId)) {
			throw new OrderCreationBusyException('Invoice processing is busy; retry delivery.');
		}
		try {
			$this->invoiceFailedUnlocked($bitcoinPayment);
		} finally {
			$this->releaseOrderCreationLock($cartId);
		}
	}

	public function paymentReceived(BitcoinPayment $bitcoinPayment): void
	{
		// Serialize the complete read/modify/write sequence, not just order creation.
		$cartId = $bitcoinPayment->getCartId();
		if (false === $this->acquireOrderCreationLock($cartId)) {
			throw new OrderCreationBusyException('Invoice processing is busy; retry delivery.');
		}
		try {
			$this->paymentReceivedUnlocked($bitcoinPayment);
		} finally {
			$this->releaseOrderCreationLock($cartId);
		}
	}

	public function paymentReceivedCreateAfter(BitcoinPayment $bitcoinPayment): void
	{
		// Serialize the complete read/modify/write sequence, not just order creation.
		$cartId = $bitcoinPayment->getCartId();
		if (false === $this->acquireOrderCreationLock($cartId)) {
			throw new OrderCreationBusyException('Invoice processing is busy; retry delivery.');
		}
		try {
			$this->paymentReceivedCreateAfterUnlocked($bitcoinPayment);
		} finally {
			$this->releaseOrderCreationLock($cartId);
		}
	}

	public function paymentSettled(BitcoinPayment $bitcoinPayment): void
	{
		// Serialize the complete read/modify/write sequence, not just order creation.
		$cartId = $bitcoinPayment->getCartId();
		if (false === $this->acquireOrderCreationLock($cartId)) {
			throw new OrderCreationBusyException('Invoice processing is busy; retry delivery.');
		}
		try {
			$this->paymentSettledUnlocked($bitcoinPayment);
		} finally {
			$this->releaseOrderCreationLock($cartId);
		}
	}

	/**
	 * @throws \JsonException
	 * @throws \PrestaShopDatabaseException
	 * @throws \PrestaShopException
	 */
	private function invoiceSettledUnlocked(BitcoinPayment $bitcoinPayment): void
	{
		// Get the order
		$order = new \Order($bitcoinPayment->getOrderId());
		if (\Validate::isLoadedObject($order) && $this->preserveClosedOrder($bitcoinPayment, $order)) {
			return;
		}

		if (false === \Validate::isLoadedObject($order)) {
			\PrestaShopLogger::addLog(\sprintf("[ERROR] Could not load order '%s' for settled invoice", $bitcoinPayment->getOrderId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'BitcoinPayment', $bitcoinPayment->getId());

			return;
		}

		// Set the default status to be the current status
		$orderStatus = (string) $order->current_state;

		// Get the store ID
		$storeID = $this->configuration->get(Constants::CONFIGURATION_BTCPAY_STORE_ID);

		// Grab the invoice from the server
		$invoice = $this->client->invoice()->getInvoice($storeID, $bitcoinPayment->getInvoiceId());

		// Ensure the invoice is not processing
		if ($invoice->isProcessing()) {
			\PrestaShopLogger::addLog(\sprintf("[ERROR] Invoice '%s' should not be processing when 'InvoiceSettled' has been received", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'Order', $order->id);

			return;
		}

		// Only an invoice whose status is Settled proves the payment. The SDK's
		// isSettled() also returns true for an Expired invoice whose
		// additionalStatus is PaidLate (the payment may be an unconfirmed,
		// replaceable transaction), and isMarked() is also true for invoices the
		// merchant marked invalid. A manual "mark paid" sets the Settled status,
		// so the status field covers both settlement paths.
		if (Invoice::STATUS_SETTLED === $invoice->getStatus()) {
			$orderStatus = (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_PAID);
		}

		// If nothing changed, return
		if ((string) $order->current_state === $orderStatus) {
			\PrestaShopLogger::addLog('[INFO] The state is the same as the one received', \PrestaShopLogger::LOG_SEVERITY_LEVEL_INFORMATIVE, null, 'Order', $order->id);

			if ($this->orderStateIsPaid($orderStatus)) {
				$this->bookAndLink($bitcoinPayment, $order);
			}

			return;
		}

		// Store the updated status
		$this->updateOrderStatus($bitcoinPayment, $orderStatus, $invoice);
	}

	/**
	 * @throws \JsonException
	 * @throws \PrestaShopDatabaseException
	 * @throws \PrestaShopException
	 */
	private function invoiceFailedUnlocked(BitcoinPayment $bitcoinPayment): void
	{
		// Get the order
		$order = new \Order($bitcoinPayment->getOrderId());
		if (false === \Validate::isLoadedObject($order)) {
			\PrestaShopLogger::addLog(\sprintf("[ERROR] Could not load order '%s' for failed invoice", $bitcoinPayment->getOrderId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'BitcoinPayment', $bitcoinPayment->getId());

			return;
		}

		// Set the default status to be the current status
		$orderStatus = (string) $order->current_state;

		// Get the store ID
		$storeID = $this->configuration->get(Constants::CONFIGURATION_BTCPAY_STORE_ID);

		// Grab the invoice from the server
		$invoice = $this->client->invoice()->getInvoice($storeID, $bitcoinPayment->getInvoiceId());

		// Change the order status if needed
		if ($invoice->isInvalid() || $invoice->isExpired()) {
			// Expiration for the invoice has passed, so mark it failed
			$orderStatus = (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_FAILED);
		}

		// Transaction was marked as invalid via BTCPay Server
		if ($invoice->isMarked()) {
			$orderStatus = (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_FAILED);
		}

		// If nothing changed, return (an order already cancelled after a failure is not touched again)
		$failedState   = (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_FAILED);
		$canceledState = (string) $this->configuration->get('PS_OS_CANCELED');
		if ((string) $order->current_state === $orderStatus
			|| ($orderStatus === $failedState && (string) $order->current_state === $canceledState)) {
			\PrestaShopLogger::addLog('[INFO] The state is the same as the one received', \PrestaShopLogger::LOG_SEVERITY_LEVEL_INFORMATIVE, null, 'Order', $order->id);

			return;
		}

		// Update the status
		if (!$this->updateOrderStatus($bitcoinPayment, $orderStatus, $invoice)) {
			return;
		}

		// A partial payment stays failed so cancelling does not restock goods that were paid for
		if ($orderStatus === $failedState && $invoice->isPartiallyPaid()) {
			\PrestaShopLogger::addLog(\sprintf("[WARNING] Invoice '%s' expired after a partial payment: refund or complete the order manually", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_WARNING, null, 'Order', (int) $bitcoinPayment->getOrderId());
			CustomerMessage::addToOrder($this->context->shop, new \Order($bitcoinPayment->getOrderId()), \sprintf("BTCPay Server: invoice '%s' expired or invalid. WARNING: the invoice was PARTIALLY PAID before expiring; the amount received must be refunded or the order completed manually.", $invoice->getId()));
		} elseif ($orderStatus === $failedState && '' !== $canceledState && $canceledState !== $failedState) {
			$this->addHistory((int) $bitcoinPayment->getOrderId(), $canceledState, true);
			CustomerMessage::addToOrder($this->context->shop, new \Order($bitcoinPayment->getOrderId()), \sprintf("BTCPay Server: invoice '%s' expired or invalid, order cancelled and products put back in stock.", $invoice->getId()));
		}
	}

	/**
	 * @throws \JsonException
	 * @throws \PrestaShopDatabaseException
	 * @throws \PrestaShopException
	 */
	private function paymentReceivedUnlocked(BitcoinPayment $bitcoinPayment): void
	{
		// Get the order
		$order = new \Order($bitcoinPayment->getOrderId());
		if (\Validate::isLoadedObject($order) && $this->preserveClosedOrder($bitcoinPayment, $order)) {
			return;
		}

		// Get the store ID
		$storeID = $this->configuration->get(Constants::CONFIGURATION_BTCPAY_STORE_ID);

		// Grab the invoice from the server
		$invoice = $this->client->invoice()->getInvoice($storeID, $bitcoinPayment->getInvoiceId());

		// Set the default status to be the current status
		$orderStatus = $this->statusFromInvoice($invoice, (string) $order->current_state);

		// If nothing changed, return
		if ((string) $order->current_state === $orderStatus) {
			\PrestaShopLogger::addLog(\sprintf("[INFO] The state is the same as the one received for invoice '%s'", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_INFORMATIVE, null, 'Order', $order->id);

			return;
		}

		// Store the updated status
		$this->updateOrderStatus($bitcoinPayment, $orderStatus, $invoice);
	}

	/**
	 * @throws OrderCreationBusyException
	 * @throws \JsonException
	 * @throws \PrestaShopDatabaseException
	 * @throws \PrestaShopException
	 */
	private function paymentReceivedCreateAfterUnlocked(BitcoinPayment $bitcoinPayment): void
	{
		$this->createOrderAfterPayment($bitcoinPayment);
	}

	/**
	 * @throws \JsonException
	 * @throws \PrestaShopDatabaseException
	 * @throws \PrestaShopException
	 */
	private function paymentSettledUnlocked(BitcoinPayment $bitcoinPayment): void
	{
		// Get the order
		$order = new \Order($bitcoinPayment->getOrderId());
		if (false === \Validate::isLoadedObject($order)) {
			\PrestaShopLogger::addLog(\sprintf("[ERROR] Could not load order '%s' for settled payment", $bitcoinPayment->getOrderId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'BitcoinPayment', $bitcoinPayment->getId());

			return;
		}

		$orderInvoice = $this->orderInvoice($order);

		// Get the store ID
		$storeID = $this->configuration->get(Constants::CONFIGURATION_BTCPAY_STORE_ID);

		// Grab the payments from the server
		$paymentMethods = $this->client->invoice()->getPaymentMethods($storeID, $bitcoinPayment->getInvoiceId());

		// Use the order currency precision when recording the converted amount, the
		// conversion itself derives its scale from the inputs to stay lossless
		$currency  = \Currency::getCurrencyInstance((int) $order->id_currency);
		$precision = \Validate::isLoadedObject($currency) ? (int) $currency->precision : 2;
		$settled   = [];

		foreach ($paymentMethods as $paymentMethod) {
			foreach ($paymentMethod->getPayments() as $payment) {
				if (Invoice::STATUS_SETTLED !== $payment->getStatus()) {
					continue;
				}

				// Convert the settled payment to the order currency; malformed or
				// non-positive amounts must never reach the payment books
				$raw = CheckoutGuard::convertAmount($payment->getValue(), $paymentMethod->getRate());
				if (null === $raw) {
					\PrestaShopLogger::addLog(\sprintf("[WARNING] Ignoring settled payment '%s' with invalid or non-positive amount '%s' (rate '%s')", $payment->getTransactionId(), $payment->getValue(), $paymentMethod->getRate()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_WARNING, null, 'Order', $order->id);

					continue;
				}

				$settled[] = [
					'transactionId' => (string) $payment->getTransactionId(),
					'raw'           => $raw,
				];
			}
		}

		$booked  = OrderPaymentRepository::amountsByTransactionId($order);
		$allRaws = [];
		$pending = [];
		$already = '0';

		foreach ($settled as $item) {
			$allRaws[] = $item['raw'];

			if (isset($booked[$item['transactionId']])) {
				$already = \bcadd($already, $booked[$item['transactionId']], $precision);

				continue;
			}

			$pending[] = $item;
		}

		$amounts = PaymentAmounts::allocateRoundedAmounts(
			\array_column($pending, 'raw'),
			$precision,
			$allRaws,
			$already
		);

		foreach ($pending as $index => $item) {
			if ($order->addOrderPayment((float) $amounts[$index], null, $item['transactionId'], null, null, $orderInvoice)
				&& $this->isClosedOrder($order)) {
				// The cart lock and payment transaction ID make this once per booked payment,
				// including when InvoicePaymentSettled arrives before InvoiceSettled.
				$this->notifyLatePayment($bitcoinPayment, $order, $amounts[$index], $item['transactionId']);
			}
		}
	}

	/**
	 * @throws \JsonException
	 * @throws \PrestaShopDatabaseException
	 * @throws \PrestaShopException
	 */
	private function createOrderAfterPayment(BitcoinPayment $bitcoinPayment): void
	{
		// Generate an order only if there is not another one with this cart
		if (null !== ($existing = \Order::getByCartId($bitcoinPayment->getCartId()))) {
			if (false === $bitcoinPayment->hasOrder()) {
				$bitcoinPayment->setOrderId((int) $existing->id);
				$bitcoinPayment->update(true);
			}

			// paymentReceived books when it marks paid; only book here if already paid
			$wasAlreadyPaid = $this->orderStateIsPaid((string) $existing->current_state);

			// We already have an order, so process as normal
			$this->paymentReceivedUnlocked($bitcoinPayment);

			if ($wasAlreadyPaid) {
				$this->bookAndLink($bitcoinPayment, $existing);
			}

			return;
		}

		// Get the store ID
		$storeID = $this->configuration->get(Constants::CONFIGURATION_BTCPAY_STORE_ID);

		// Grab the invoice from the server
		$invoice = $this->client->invoice()->getInvoice($storeID, $bitcoinPayment->getInvoiceId());

		// Only create an order once BTCPay has actually seen a payment
		if (false === CheckoutGuard::canCreateOrder(
			$invoice->isPartiallyPaid(),
			$invoice->isProcessing(),
			$invoice->isPaidLate(),
			$invoice->isOverpaid(),
			Invoice::STATUS_SETTLED === $invoice->getStatus()
		)) {
			\PrestaShopLogger::addLog(\sprintf("[INFO] Invoice '%s' has not received a payment yet, skipping order creation", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_INFORMATIVE, null, 'BitcoinPayment', $bitcoinPayment->getId());

			return;
		}

		if (false === $this->hydrateSnapshotFromInvoice($bitcoinPayment, $invoice)) {
			return;
		}

		// Compare the BTCPay invoice, stored amount, and current cart before creating the order
		$cart = new \Cart($bitcoinPayment->getCartId());
		if (false === $this->checkoutValueHolds($bitcoinPayment, $invoice, $cart, null)) {
			\PrestaShopLogger::addLog(\sprintf("[ERROR] Invoice '%s' amount/currency does not match the stored snapshot or current cart", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'BitcoinPayment', $bitcoinPayment->getId());

			return;
		}

		// Fetch the secure key, which is used to check if the order has been made from this store
		if (null === ($invoiceData = $invoice->getData()) || !\array_key_exists('metadata', $invoiceData) || !\array_key_exists('posData', $invoiceData['metadata'])) {
			\PrestaShopLogger::addLog('[ERROR] Secure key was not defined', \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR);

			return;
		}

		// validateOrder into paid inserts an empty payment; create confirming then transition
		$targetStatus = $this->statusFromInvoice($invoice, (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_WAITING));
		$createStatus = $this->orderStateIsPaid($targetStatus)
			? (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_CONFIRMING)
			: $targetStatus;

		// Grab the secure key
		$secureKey = $invoiceData['metadata']['posData'];

		if ($invoice->isPaidLate()) {
			// Add a regular log
			\PrestaShopLogger::addLog(\sprintf("[INFO] User paid after expiration for this invoice '%s'", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_INFORMATIVE);
		}

		\PrestaShopLogger::addLog(\sprintf("[INFO] Creating actual order for invoice '%s'", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_INFORMATIVE, null, 'BitcoinPayment', $bitcoinPayment->getId());

		$this->module->validateOrder(
			$bitcoinPayment->getCartId(),
			$createStatus,
			$bitcoinPayment->getAmount(),
			$this->module->displayName,
			null,
			[],
			null,
			false,
			$secureKey,
			$this->context->shop
		);

		// Get the new order ID
		$order = \Order::getByCartId($bitcoinPayment->getCartId());
		if (null === $order || 0 === (int) $order->id) {
			\PrestaShopLogger::addLog(\sprintf("[ERROR] Order was not created for invoice '%s'", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'BitcoinPayment', $bitcoinPayment->getId());

			return;
		}

		// Store the new order ID and set the proper status
		$bitcoinPayment->setOrderId($order->id);
		$bitcoinPayment->setStatus($createStatus);

		// Update the object
		if (false === $bitcoinPayment->update(true)) {
			$error = \sprintf('[ERROR] Could not update bitcoin_payment: %s', \Db::getInstance()->getMsgError());
			\PrestaShopLogger::addLog($error, \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'BitcoinPayment', $bitcoinPayment->getId());

			throw new \RuntimeException($error);
		}

		if ($createStatus !== $targetStatus) {
			$this->updateOrderStatus($bitcoinPayment, $targetStatus, $invoice);
		}
	}

	/**
	 * Acquire a connection-scoped MySQL advisory lock for a cart.
	 *
	 * The lock is shared across PHP processes, so it serializes the webhook and
	 * customer return paths. MySQL releases it automatically if the process dies.
	 */
	private function acquireOrderCreationLock(int $cartId): bool
	{
		$lockName = \sprintf('btcpay_order_cart_%d', $cartId);
		$acquired = \Db::getInstance()->getValue(\sprintf("SELECT GET_LOCK('%s', %d)", \pSQL($lockName), self::ORDER_CREATION_LOCK_TIMEOUT_SECONDS), false);

		if ('1' === (string) $acquired) {
			return true;
		}

		\PrestaShopLogger::addLog(\sprintf("[WARN] Could not acquire order creation lock for cart '%d'", $cartId), \PrestaShopLogger::LOG_SEVERITY_LEVEL_WARNING, null, 'Cart', $cartId);

		return false;
	}

	private function releaseOrderCreationLock(int $cartId): void
	{
		$lockName = \sprintf('btcpay_order_cart_%d', $cartId);
		\Db::getInstance()->getValue(\sprintf("SELECT RELEASE_LOCK('%s')", \pSQL($lockName)), false);
	}

	/**
	 * @return bool true when the order status was changed
	 *
	 * @throws \JsonException
	 * @throws \PrestaShopDatabaseException
	 * @throws \PrestaShopException
	 */
	private function updateOrderStatus(BitcoinPayment $bitcoinPayment, string $orderStatus, Invoice $invoice): bool
	{
		$order = new \Order($bitcoinPayment->getOrderId());

		$currentPaid = \Validate::isLoadedObject($currentState = $order->getCurrentOrderState()) && (bool) $currentState->paid;
		$targetPaid  = $this->orderStateIsPaid($orderStatus);

		// Do not downgrade orders that are already paid when protection is enabled
		if (false === CheckoutGuard::paidTransitionAllowed($this->protectsOrders(), $currentPaid, $targetPaid)) {
			\PrestaShopLogger::addLog(\sprintf("[WARN] Refusing to move paid order to state '%s'", $orderStatus), \PrestaShopLogger::LOG_SEVERITY_LEVEL_WARNING, null, 'Order', $order->id);
			CustomerMessage::addToOrder($this->context->shop, $order, \sprintf("BTCPay Server: ignored a status change to '%s' because the order is already paid.", $orderStatus));

			return false;
		}

		// Never mark an order paid unless the invoice status itself is Settled;
		// Expired/Invalid invoices with PaidLate or Marked additional statuses must
		// not complete payment.
		if ($targetPaid && Invoice::STATUS_SETTLED !== $invoice->getStatus()) {
			\PrestaShopLogger::addLog(\sprintf("[ERROR] Refusing to mark order paid; invoice '%s' has status '%s' instead of 'Settled'", $invoice->getId(), $invoice->getStatus()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'Order', $order->id);

			return false;
		}

		// Verify the invoice still matches the checkout snapshot before marking paid
		if ($targetPaid && false === $this->checkoutValueHolds($bitcoinPayment, $invoice, null, $order)) {
			\PrestaShopLogger::addLog(\sprintf("[ERROR] Refusing to mark order paid; invoice '%s' amount/currency does not match the checkout snapshot", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'Order', $order->id);

			return false;
		}

		// Set the status
		$bitcoinPayment->setStatus($orderStatus);

		// Update the object
		if (false === $bitcoinPayment->update(true)) {
			$error = \sprintf('[ERROR] Could not update bitcoin_payment: %s', \Db::getInstance()->getMsgError());
			\PrestaShopLogger::addLog($error, \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'BitcoinPayment', $bitcoinPayment->getId());

			throw new \RuntimeException($error);
		}

		if ($targetPaid) {
			$this->bookAndLink($bitcoinPayment, $order);
		}

		$this->addHistory((int) $bitcoinPayment->getOrderId(), $orderStatus, true);

		if ($targetPaid) {
			$this->linkOrderPayments($order);
		}

		return true;
	}

	/**
	 * @throws \PrestaShopDatabaseException
	 * @throws \PrestaShopException
	 */
	private function addHistory(int $orderId, string $orderStatus, bool $withEmail): void
	{
		$orderHistory           = new \OrderHistory();
		$orderHistory->id_order = $orderId;

		// Third arg: reuse existing payments when moving to a paid state (PrestaShop invoice generation)
		$orderHistory->changeIdOrderState((int) $orderStatus, $orderId, true);

		// addWithemail() is PrestaShop's real method name; add() alone never notifies the customer
		if ($withEmail) {
			$orderHistory->addWithemail(true);
		} else {
			$orderHistory->add();
		}
	}

	private function statusFromInvoice(Invoice $invoice, string $default): string
	{
		// Map the authoritative BTCPay invoice state to a PrestaShop order state
		$orderStatus = $default;

		if ($invoice->isPartiallyPaid()) {
			$orderStatus = (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_WAITING);
		}

		if ($invoice->isProcessing()) {
			$orderStatus = (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_CONFIRMING);
		}

		if ($invoice->isPaidLate()) {
			$orderStatus = (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_CONFIRMING);
		}

		if ($invoice->isOverpaid()) {
			$orderStatus = (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_CONFIRMING);
		}

		// isSettled() in the SDK is true for the PaidLate additional status as
		// well (an Expired invoice paid with an unconfirmed, replaceable
		// transaction), so only an invoice with status Settled may promote the
		// order to paid.
		if (Invoice::STATUS_SETTLED === $invoice->getStatus()) {
			$orderStatus = (string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_PAID);
		}

		return $orderStatus;
	}

	private function isClosedOrder(\Order $order): bool
	{
		return \in_array((string) $order->current_state, [
			(string) $this->configuration->get('PS_OS_CANCELED'),
			(string) $this->configuration->get(Constants::CONFIGURATION_ORDER_STATE_FAILED),
		], true);
	}

	private function notifyLatePayment(BitcoinPayment $payment, \Order $order, string $amount, string $transactionId): void
	{
		$language = new \Language((int) \Configuration::get('PS_LANG_DEFAULT', null, null, (int) $order->id_shop));
		$message  = $this->context->getTranslator()->trans('Payment arrived after cancellation: complete or refund the order manually.', [], 'Modules.Btcpay.Admin', $language->locale);
		$details  = \sprintf('BTCPay Server: order #%d, invoice %s, payment %s, amount %s %s. %s', $order->id, $payment->getInvoiceId(), $transactionId, $amount, \Currency::getCurrencyInstance((int) $order->id_currency)->iso_code, $message);

		// Use PrestaShop's merchant log emails, as for other processing errors.
		\PrestaShopLogger::addLog($details, \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'Order', (int) $order->id);
		CustomerMessage::addToOrder($this->context->shop, $order, $details);
	}

	private function preserveClosedOrder(BitcoinPayment $payment, \Order $order): bool
	{
		if (!$this->isClosedOrder($order)) {
			return false;
		}
		// Account for confirmed funds without reopening, stock movement or paid email.
		$this->bookAndLink($payment, $order);

		return true;
	}

	private function orderStateIsPaid(string $orderStatus): bool
	{
		$state = new \OrderState((int) $orderStatus);

		return \Validate::isLoadedObject($state) && (bool) $state->paid;
	}

	private function protectsOrders(): bool
	{
		return (bool) $this->configuration->get(Constants::CONFIGURATION_PROTECT_ORDERS, true);
	}

	private function invoiceAmount(Invoice $invoice): ?string
	{
		$data = $invoice->getData();
		if (!\is_array($data) || !isset($data['amount']) || !\is_string($data['amount']) || '' === $data['amount']) {
			return null;
		}

		// Reject negative or malformed amounts; zero is allowed for free orders
		if (false === CheckoutGuard::isNonNegativeAmount($data['amount'])) {
			return null;
		}

		return $data['amount'];
	}

	private function invoiceCurrency(Invoice $invoice): ?string
	{
		$data = $invoice->getData();
		if (!\is_array($data) || !isset($data['currency']) || !\is_string($data['currency']) || '' === $data['currency']) {
			return null;
		}

		return \strtoupper($data['currency']);
	}

	/**
	 * @throws \PrestaShopDatabaseException
	 * @throws \PrestaShopException
	 */
	private function hydrateSnapshotFromInvoice(BitcoinPayment $payment, Invoice $invoice): bool
	{
		$amount = $this->invoiceAmount($invoice);
		if (null === $amount) {
			\PrestaShopLogger::addLog(\sprintf("[ERROR] Invoice '%s' is missing amount", $invoice->getId()), \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'BitcoinPayment', $payment->getId());

			return false;
		}

		// Backfill amount for rows created before amount was persisted on the ObjectModel
		if (null === $payment->getAmount() || '' === $payment->getAmount()) {
			$payment->setAmount($amount);
			if (false === $payment->update(true)) {
				$error = \sprintf('[ERROR] Could not persist checkout snapshot: %s', \Db::getInstance()->getMsgError());
				\PrestaShopLogger::addLog($error, \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, null, 'BitcoinPayment', $payment->getId());

				return false;
			}
		}

		return true;
	}

	private function checkoutValueHolds(BitcoinPayment $payment, Invoice $invoice, ?\Cart $cart, ?\Order $order): bool
	{
		$invoiceAmount   = $this->invoiceAmount($invoice);
		$invoiceCurrency = $this->invoiceCurrency($invoice);
		$storedAmount    = $payment->getAmount();

		if (null === $invoiceAmount || null === $invoiceCurrency || null === $storedAmount || '' === $storedAmount) {
			return false;
		}

		if (false === CheckoutGuard::amountsMatch($invoiceAmount, $storedAmount)) {
			return false;
		}

		if (null !== $cart) {
			$cartAmount   = (string) $cart->getOrderTotal(true);
			$cartCurrency = \strtoupper((string) \Currency::getCurrencyInstance($cart->id_currency)->iso_code);
			if (false === CheckoutGuard::amountsMatch($storedAmount, $cartAmount) || $cartCurrency !== $invoiceCurrency) {
				return false;
			}
		}

		if (null !== $order) {
			$orderAmount   = (string) $order->total_paid_tax_incl;
			$orderCurrency = \strtoupper((string) \Currency::getCurrencyInstance($order->id_currency)->iso_code);
			if (false === CheckoutGuard::amountsMatch($storedAmount, $orderAmount) || $orderCurrency !== $invoiceCurrency) {
				return false;
			}
		}

		return true;
	}

	private function bookAndLink(BitcoinPayment $bitcoinPayment, \Order $order): void
	{
		$this->paymentSettledUnlocked($bitcoinPayment);
		$this->linkOrderPayments($order);
	}

	private function orderInvoice(\Order $order): ?\OrderInvoice
	{
		$invoices = $order->getInvoicesCollection()->getResults();
		if ([] === $invoices || !$invoices[0] instanceof \OrderInvoice) {
			return null;
		}

		return $invoices[0];
	}

	private function linkOrderPayments(\Order $order): void
	{
		$invoice = $this->orderInvoice($order);
		if (null === $invoice) {
			return;
		}

		OrderInvoicePaymentLinker::linkUnlinkedPayments((int) $order->id, (int) $invoice->id);
	}
}
