<?php

namespace BTCPay\Tests\Invoice;

use BTCPay\Constants;
use BTCPay\Invoice\Processor;
use BTCPayServer\Result\Invoice;
use PHPUnit\Framework\TestCase;
use PrestaShop\PrestaShop\Adapter\Configuration;

class StatusFromInvoiceTest extends TestCase
{
	private const STATE_WAITING    = '10';
	private const STATE_CONFIRMING = '11';
	private const STATE_PAID       = '12';

	/** @var Processor */
	private $processor;

	protected function setUp(): void
	{
		Configuration::$values = [
			Constants::CONFIGURATION_ORDER_STATE_WAITING    => self::STATE_WAITING,
			Constants::CONFIGURATION_ORDER_STATE_CONFIRMING => self::STATE_CONFIRMING,
			Constants::CONFIGURATION_ORDER_STATE_PAID       => self::STATE_PAID,
		];

		$reflection = new \ReflectionClass(Processor::class);
		$processor  = $reflection->newInstanceWithoutConstructor();
		$property   = $reflection->getProperty('configuration');
		$property->setAccessible(true);
		$property->setValue($processor, new Configuration());

		$this->processor = $processor;
	}

	private function statusFromInvoice(string $status, string $additionalStatus, string $default = self::STATE_WAITING): string
	{
		$method = new \ReflectionMethod(Processor::class, 'statusFromInvoice');
		$method->setAccessible(true);

		return $method->invoke(
			$this->processor,
			new Invoice([
				'id'               => 'invoice-1',
				'status'           => $status,
				'additionalStatus' => $additionalStatus,
			]),
			$default
		);
	}

	public function testOnlySettledStatusMarksOrderPaid(): void
	{
		$this->assertSame(self::STATE_PAID, $this->statusFromInvoice(Invoice::STATUS_SETTLED, 'None'));
		$this->assertSame(self::STATE_PAID, $this->statusFromInvoice(Invoice::STATUS_SETTLED, Invoice::ADDITIONAL_STATUS_PAID_OVER));
		$this->assertSame(self::STATE_PAID, $this->statusFromInvoice(Invoice::STATUS_SETTLED, Invoice::ADDITIONAL_STATUS_MARKED));
	}

	public function testExpiredPaidLateInvoiceNeverMarksOrderPaid(): void
	{
		// BTCPay leaves an invoice that is paid after expiration in the Expired
		// status (possibly with an unconfirmed, replaceable payment). Only the
		// status field proves settlement, so this invoice must stay confirming.
		$this->assertSame(self::STATE_CONFIRMING, $this->statusFromInvoice(Invoice::STATUS_EXPIRED, Invoice::ADDITIONAL_STATUS_PAID_LATE));
	}

	public function testProcessingAndPartialStatesRemainUnpaid(): void
	{
		$this->assertSame(self::STATE_CONFIRMING, $this->statusFromInvoice(Invoice::STATUS_PROCESSING, 'None'));
		$this->assertSame(self::STATE_CONFIRMING, $this->statusFromInvoice(Invoice::STATUS_PROCESSING, Invoice::ADDITIONAL_STATUS_PAID_OVER));
		$this->assertSame(self::STATE_WAITING, $this->statusFromInvoice(Invoice::STATUS_NEW, Invoice::ADDITIONAL_STATUS_PAID_PARTIAL));
		$this->assertSame(self::STATE_WAITING, $this->statusFromInvoice(Invoice::STATUS_EXPIRED, Invoice::ADDITIONAL_STATUS_PAID_PARTIAL));
	}

	public function testExpiredUnpaidInvoiceKeepsDefaultState(): void
	{
		$this->assertSame('77', $this->statusFromInvoice(Invoice::STATUS_EXPIRED, 'None', '77'));
	}

	public function testInvalidInvoiceKeepsDefaultState(): void
	{
		$this->assertSame('77', $this->statusFromInvoice(Invoice::STATUS_INVALID, 'None', '77'));
	}

	public function testManuallyInvalidatedInvoiceKeepsDefaultState(): void
	{
		// An invoice the merchant marked invalid has Status=Invalid and
		// additionalStatus=Marked; Marked alone must never imply settlement.
		$this->assertSame('77', $this->statusFromInvoice(Invoice::STATUS_INVALID, Invoice::ADDITIONAL_STATUS_MARKED, '77'));
	}
}
