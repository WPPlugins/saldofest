<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram;

/**
 * Class representing SupplyChainTradeTransactionType
 *
 * XSD Type: SupplyChainTradeTransactionType
 */
class SupplyChainTradeTransactionType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeAgreementType|null $applicableHeaderTradeAgreement
     */
    private $applicableHeaderTradeAgreement = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeDeliveryType|null $applicableHeaderTradeDelivery
     */
    private $applicableHeaderTradeDelivery = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeSettlementType|null $applicableHeaderTradeSettlement
     */
    private $applicableHeaderTradeSettlement = null;
    /**
     * Gets as applicableHeaderTradeAgreement
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeAgreementType|null
     */
    public function getApplicableHeaderTradeAgreement()
    {
        return $this->applicableHeaderTradeAgreement;
    }
    /**
     * Sets a new applicableHeaderTradeAgreement
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeAgreementType $applicableHeaderTradeAgreement
     * @return self
     */
    public function setApplicableHeaderTradeAgreement(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeAgreementType $applicableHeaderTradeAgreement)
    {
        $this->applicableHeaderTradeAgreement = $applicableHeaderTradeAgreement;
        return $this;
    }
    /**
     * Gets as applicableHeaderTradeDelivery
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeDeliveryType|null
     */
    public function getApplicableHeaderTradeDelivery()
    {
        return $this->applicableHeaderTradeDelivery;
    }
    /**
     * Sets a new applicableHeaderTradeDelivery
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeDeliveryType $applicableHeaderTradeDelivery
     * @return self
     */
    public function setApplicableHeaderTradeDelivery(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeDeliveryType $applicableHeaderTradeDelivery)
    {
        $this->applicableHeaderTradeDelivery = $applicableHeaderTradeDelivery;
        return $this;
    }
    /**
     * Gets as applicableHeaderTradeSettlement
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeSettlementType|null
     */
    public function getApplicableHeaderTradeSettlement()
    {
        return $this->applicableHeaderTradeSettlement;
    }
    /**
     * Sets a new applicableHeaderTradeSettlement
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeSettlementType $applicableHeaderTradeSettlement
     * @return self
     */
    public function setApplicableHeaderTradeSettlement(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram\HeaderTradeSettlementType $applicableHeaderTradeSettlement)
    {
        $this->applicableHeaderTradeSettlement = $applicableHeaderTradeSettlement;
        return $this;
    }
}
