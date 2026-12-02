<?php

declare(strict_types=1);

namespace App\Exceptions\Voucher;

class InvalidRefundException extends VoucherException
{
    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function orderNotRedeemed(): self
    {
        return new self('order_not_redeemed', 'This voucher was never redeemed on this order.');
    }

    public static function alreadyRefunded(): self
    {
        return new self('order_already_refunded', 'Everything redeemed on this order has already been refunded.');
    }

    public static function exceedsRedeemed(string $refundable): self
    {
        return new self('refund_exceeds_redeemed', "Refund exceeds the amount redeemed on this order (refundable: {$refundable} EUR).");
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
