<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing TradeSettlementLineMonetarySummationType
 *
 * XSD Type: TradeSettlementLineMonetarySummationType
 */
class TradeSettlementLineMonetarySummationType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $lineTotalAmount
     */
    private $lineTotalAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $chargeTotalAmount
     */
    private $chargeTotalAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $allowanceTotalAmount
     */
    private $allowanceTotalAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType[] $taxTotalAmount
     */
    private $taxTotalAmount = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $grandTotalAmount
     */
    private $grandTotalAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $totalAllowanceChargeAmount
     */
    private $totalAllowanceChargeAmount = null;
    /**
     * Gets as lineTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getLineTotalAmount()
    {
        return $this->lineTotalAmount;
    }
    /**
     * Sets a new lineTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $lineTotalAmount
     * @return self
     */
    public function setLineTotalAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $lineTotalAmount = null)
    {
        $this->lineTotalAmount = $lineTotalAmount;
        return $this;
    }
    /**
     * Gets as chargeTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getChargeTotalAmount()
    {
        return $this->chargeTotalAmount;
    }
    /**
     * Sets a new chargeTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $chargeTotalAmount
     * @return self
     */
    public function setChargeTotalAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $chargeTotalAmount = null)
    {
        $this->chargeTotalAmount = $chargeTotalAmount;
        return $this;
    }
    /**
     * Gets as allowanceTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getAllowanceTotalAmount()
    {
        return $this->allowanceTotalAmount;
    }
    /**
     * Sets a new allowanceTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $allowanceTotalAmount
     * @return self
     */
    public function setAllowanceTotalAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $allowanceTotalAmount = null)
    {
        $this->allowanceTotalAmount = $allowanceTotalAmount;
        return $this;
    }
    /**
     * Adds as taxTotalAmount
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $taxTotalAmount
     */
    public function addToTaxTotalAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $taxTotalAmount)
    {
        $this->taxTotalAmount[] = $taxTotalAmount;
        return $this;
    }
    /**
     * isset taxTotalAmount
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetTaxTotalAmount($index)
    {
        return isset($this->taxTotalAmount[$index]);
    }
    /**
     * unset taxTotalAmount
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetTaxTotalAmount($index)
    {
        unset($this->taxTotalAmount[$index]);
    }
    /**
     * Gets as taxTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType[]
     */
    public function getTaxTotalAmount()
    {
        return $this->taxTotalAmount;
    }
    /**
     * Sets a new taxTotalAmount
     *
     * Factur-X 1.09 raised TaxTotalAmount to [0..2]. A single AmountType is still
     * accepted so callers written against the pre-1.09 signature keep working.
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType[]|null $taxTotalAmount
     * @return self
     */
    public function setTaxTotalAmount($taxTotalAmount = null)
    {
        if ($taxTotalAmount !== null && !is_array($taxTotalAmount)) {
            $taxTotalAmount = [$taxTotalAmount];
        }
        $this->taxTotalAmount = $taxTotalAmount;
        return $this;
    }
    /**
     * Gets as grandTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getGrandTotalAmount()
    {
        return $this->grandTotalAmount;
    }
    /**
     * Sets a new grandTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $grandTotalAmount
     * @return self
     */
    public function setGrandTotalAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $grandTotalAmount = null)
    {
        $this->grandTotalAmount = $grandTotalAmount;
        return $this;
    }
    /**
     * Gets as totalAllowanceChargeAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getTotalAllowanceChargeAmount()
    {
        return $this->totalAllowanceChargeAmount;
    }
    /**
     * Sets a new totalAllowanceChargeAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $totalAllowanceChargeAmount
     * @return self
     */
    public function setTotalAllowanceChargeAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $totalAllowanceChargeAmount = null)
    {
        $this->totalAllowanceChargeAmount = $totalAllowanceChargeAmount;
        return $this;
    }
}
