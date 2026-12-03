<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing TradePaymentPenaltyTermsType
 *
 * XSD Type: TradePaymentPenaltyTermsType
 */
class TradePaymentPenaltyTermsType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateTimeType|null $basisDateTime
     */
    private $basisDateTime = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\MeasureType|null $basisPeriodMeasure
     */
    private $basisPeriodMeasure = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $basisAmount
     */
    private $basisAmount = null;
    /**
     * @var float|null $calculationPercent
     */
    private $calculationPercent = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $actualPenaltyAmount
     */
    private $actualPenaltyAmount = null;
    /**
     * Gets as basisDateTime
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateTimeType|null
     */
    public function getBasisDateTime()
    {
        return $this->basisDateTime;
    }
    /**
     * Sets a new basisDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateTimeType|null $basisDateTime
     * @return self
     */
    public function setBasisDateTime(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateTimeType $basisDateTime = null)
    {
        $this->basisDateTime = $basisDateTime;
        return $this;
    }
    /**
     * Gets as basisPeriodMeasure
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\MeasureType|null
     */
    public function getBasisPeriodMeasure()
    {
        return $this->basisPeriodMeasure;
    }
    /**
     * Sets a new basisPeriodMeasure
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\MeasureType|null $basisPeriodMeasure
     * @return self
     */
    public function setBasisPeriodMeasure(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\MeasureType $basisPeriodMeasure = null)
    {
        $this->basisPeriodMeasure = $basisPeriodMeasure;
        return $this;
    }
    /**
     * Gets as basisAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getBasisAmount()
    {
        return $this->basisAmount;
    }
    /**
     * Sets a new basisAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $basisAmount
     * @return self
     */
    public function setBasisAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $basisAmount = null)
    {
        $this->basisAmount = $basisAmount;
        return $this;
    }
    /**
     * Gets as calculationPercent
     *
     * @return float|null
     */
    public function getCalculationPercent()
    {
        return $this->calculationPercent;
    }
    /**
     * Sets a new calculationPercent
     *
     * @param  float $calculationPercent
     * @return self
     */
    public function setCalculationPercent($calculationPercent)
    {
        $this->calculationPercent = $calculationPercent;
        return $this;
    }
    /**
     * Gets as actualPenaltyAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getActualPenaltyAmount()
    {
        return $this->actualPenaltyAmount;
    }
    /**
     * Sets a new actualPenaltyAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $actualPenaltyAmount
     * @return self
     */
    public function setActualPenaltyAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $actualPenaltyAmount = null)
    {
        $this->actualPenaltyAmount = $actualPenaltyAmount;
        return $this;
    }
}
