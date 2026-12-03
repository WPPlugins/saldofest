<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing TradeSettlementLineMonetarySummationType
 *
 * XSD Type: TradeSettlementLineMonetarySummationType
 */
class TradeSettlementLineMonetarySummationType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\AmountType|null $lineTotalAmount
     */
    private $lineTotalAmount = null;
    /**
     * Gets as lineTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\AmountType|null
     */
    public function getLineTotalAmount()
    {
        return $this->lineTotalAmount;
    }
    /**
     * Sets a new lineTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\AmountType $lineTotalAmount
     * @return self
     */
    public function setLineTotalAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\AmountType $lineTotalAmount)
    {
        $this->lineTotalAmount = $lineTotalAmount;
        return $this;
    }
}
