<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram;

/**
 * Class representing TradeSettlementLineMonetarySummationType
 *
 * XSD Type: TradeSettlementLineMonetarySummationType
 */
class TradeSettlementLineMonetarySummationType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\AmountType|null $lineTotalAmount
     */
    private $lineTotalAmount = null;
    /**
     * Gets as lineTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\AmountType|null
     */
    public function getLineTotalAmount()
    {
        return $this->lineTotalAmount;
    }
    /**
     * Sets a new lineTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\AmountType $lineTotalAmount
     * @return self
     */
    public function setLineTotalAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\AmountType $lineTotalAmount)
    {
        $this->lineTotalAmount = $lineTotalAmount;
        return $this;
    }
}
