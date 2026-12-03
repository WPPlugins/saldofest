<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing TradePriceType
 *
 * XSD Type: TradePriceType
 */
class TradePriceType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\AmountType|null $chargeAmount
     */
    private $chargeAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\QuantityType|null $basisQuantity
     */
    private $basisQuantity = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAllowanceChargeType|null $appliedTradeAllowanceCharge
     */
    private $appliedTradeAllowanceCharge = null;
    /**
     * Gets as chargeAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\AmountType|null
     */
    public function getChargeAmount()
    {
        return $this->chargeAmount;
    }
    /**
     * Sets a new chargeAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\AmountType $chargeAmount
     * @return self
     */
    public function setChargeAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\AmountType $chargeAmount)
    {
        $this->chargeAmount = $chargeAmount;
        return $this;
    }
    /**
     * Gets as basisQuantity
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\QuantityType|null
     */
    public function getBasisQuantity()
    {
        return $this->basisQuantity;
    }
    /**
     * Sets a new basisQuantity
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\QuantityType|null $basisQuantity
     * @return self
     */
    public function setBasisQuantity(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\QuantityType $basisQuantity = null)
    {
        $this->basisQuantity = $basisQuantity;
        return $this;
    }
    /**
     * Gets as appliedTradeAllowanceCharge
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAllowanceChargeType|null
     */
    public function getAppliedTradeAllowanceCharge()
    {
        return $this->appliedTradeAllowanceCharge;
    }
    /**
     * Sets a new appliedTradeAllowanceCharge
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAllowanceChargeType|null $appliedTradeAllowanceCharge
     * @return self
     */
    public function setAppliedTradeAllowanceCharge(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAllowanceChargeType $appliedTradeAllowanceCharge = null)
    {
        $this->appliedTradeAllowanceCharge = $appliedTradeAllowanceCharge;
        return $this;
    }
}
