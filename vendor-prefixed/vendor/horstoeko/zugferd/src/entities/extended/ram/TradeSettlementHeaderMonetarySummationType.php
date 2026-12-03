<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing TradeSettlementHeaderMonetarySummationType
 *
 * XSD Type: TradeSettlementHeaderMonetarySummationType
 */
class TradeSettlementHeaderMonetarySummationType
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
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $taxBasisTotalAmount
     */
    private $taxBasisTotalAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType[] $taxTotalAmount
     */
    private $taxTotalAmount = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $roundingAmount
     */
    private $roundingAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $grandTotalAmount
     */
    private $grandTotalAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $totalPrepaidAmount
     */
    private $totalPrepaidAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $duePayableAmount
     */
    private $duePayableAmount = null;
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
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $lineTotalAmount
     * @return self
     */
    public function setLineTotalAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $lineTotalAmount)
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
     * Gets as taxBasisTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getTaxBasisTotalAmount()
    {
        return $this->taxBasisTotalAmount;
    }
    /**
     * Sets a new taxBasisTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $taxBasisTotalAmount
     * @return self
     */
    public function setTaxBasisTotalAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $taxBasisTotalAmount)
    {
        $this->taxBasisTotalAmount = $taxBasisTotalAmount;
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
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType[]|null $taxTotalAmount
     * @return self
     */
    public function setTaxTotalAmount(?array $taxTotalAmount = null)
    {
        $this->taxTotalAmount = $taxTotalAmount;
        return $this;
    }
    /**
     * Gets as roundingAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getRoundingAmount()
    {
        return $this->roundingAmount;
    }
    /**
     * Sets a new roundingAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $roundingAmount
     * @return self
     */
    public function setRoundingAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $roundingAmount = null)
    {
        $this->roundingAmount = $roundingAmount;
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
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $grandTotalAmount
     * @return self
     */
    public function setGrandTotalAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $grandTotalAmount)
    {
        $this->grandTotalAmount = $grandTotalAmount;
        return $this;
    }
    /**
     * Gets as totalPrepaidAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getTotalPrepaidAmount()
    {
        return $this->totalPrepaidAmount;
    }
    /**
     * Sets a new totalPrepaidAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $totalPrepaidAmount
     * @return self
     */
    public function setTotalPrepaidAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $totalPrepaidAmount = null)
    {
        $this->totalPrepaidAmount = $totalPrepaidAmount;
        return $this;
    }
    /**
     * Gets as duePayableAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getDuePayableAmount()
    {
        return $this->duePayableAmount;
    }
    /**
     * Sets a new duePayableAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $duePayableAmount
     * @return self
     */
    public function setDuePayableAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $duePayableAmount)
    {
        $this->duePayableAmount = $duePayableAmount;
        return $this;
    }
}
