<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram;

/**
 * Class representing TradeSettlementHeaderMonetarySummationType
 *
 * XSD Type: TradeSettlementHeaderMonetarySummationType
 */
class TradeSettlementHeaderMonetarySummationType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType|null $taxBasisTotalAmount
     */
    private $taxBasisTotalAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType[] $taxTotalAmount
     */
    private $taxTotalAmount = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType|null $grandTotalAmount
     */
    private $grandTotalAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType|null $duePayableAmount
     */
    private $duePayableAmount = null;
    /**
     * Gets as taxBasisTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType|null
     */
    public function getTaxBasisTotalAmount()
    {
        return $this->taxBasisTotalAmount;
    }
    /**
     * Sets a new taxBasisTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType $taxBasisTotalAmount
     * @return self
     */
    public function setTaxBasisTotalAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType $taxBasisTotalAmount)
    {
        $this->taxBasisTotalAmount = $taxBasisTotalAmount;
        return $this;
    }
    /**
     * Adds as taxTotalAmount
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType $taxTotalAmount
     */
    public function addToTaxTotalAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType $taxTotalAmount)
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
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType[]
     */
    public function getTaxTotalAmount()
    {
        return $this->taxTotalAmount;
    }
    /**
     * Sets a new taxTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType[]|null $taxTotalAmount
     * @return self
     */
    public function setTaxTotalAmount(?array $taxTotalAmount = null)
    {
        $this->taxTotalAmount = $taxTotalAmount;
        return $this;
    }
    /**
     * Gets as grandTotalAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType|null
     */
    public function getGrandTotalAmount()
    {
        return $this->grandTotalAmount;
    }
    /**
     * Sets a new grandTotalAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType $grandTotalAmount
     * @return self
     */
    public function setGrandTotalAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType $grandTotalAmount)
    {
        $this->grandTotalAmount = $grandTotalAmount;
        return $this;
    }
    /**
     * Gets as duePayableAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType|null
     */
    public function getDuePayableAmount()
    {
        return $this->duePayableAmount;
    }
    /**
     * Sets a new duePayableAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType $duePayableAmount
     * @return self
     */
    public function setDuePayableAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\AmountType $duePayableAmount)
    {
        $this->duePayableAmount = $duePayableAmount;
        return $this;
    }
}
