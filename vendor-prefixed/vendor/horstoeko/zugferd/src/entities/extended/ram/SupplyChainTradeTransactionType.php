<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing SupplyChainTradeTransactionType
 *
 * XSD Type: SupplyChainTradeTransactionType
 */
class SupplyChainTradeTransactionType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\SupplyChainTradeLineItemType[] $includedSupplyChainTradeLineItem
     */
    private $includedSupplyChainTradeLineItem = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeAgreementType|null $applicableHeaderTradeAgreement
     */
    private $applicableHeaderTradeAgreement = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeDeliveryType|null $applicableHeaderTradeDelivery
     */
    private $applicableHeaderTradeDelivery = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeSettlementType|null $applicableHeaderTradeSettlement
     */
    private $applicableHeaderTradeSettlement = null;
    /**
     * Adds as includedSupplyChainTradeLineItem
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\SupplyChainTradeLineItemType $includedSupplyChainTradeLineItem
     */
    public function addToIncludedSupplyChainTradeLineItem(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\SupplyChainTradeLineItemType $includedSupplyChainTradeLineItem)
    {
        $this->includedSupplyChainTradeLineItem[] = $includedSupplyChainTradeLineItem;
        return $this;
    }
    /**
     * isset includedSupplyChainTradeLineItem
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetIncludedSupplyChainTradeLineItem($index)
    {
        return isset($this->includedSupplyChainTradeLineItem[$index]);
    }
    /**
     * unset includedSupplyChainTradeLineItem
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetIncludedSupplyChainTradeLineItem($index)
    {
        unset($this->includedSupplyChainTradeLineItem[$index]);
    }
    /**
     * Gets as includedSupplyChainTradeLineItem
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\SupplyChainTradeLineItemType[]
     */
    public function getIncludedSupplyChainTradeLineItem()
    {
        return $this->includedSupplyChainTradeLineItem;
    }
    /**
     * Sets a new includedSupplyChainTradeLineItem
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\SupplyChainTradeLineItemType[] $includedSupplyChainTradeLineItem
     * @return self
     */
    public function setIncludedSupplyChainTradeLineItem(array $includedSupplyChainTradeLineItem)
    {
        $this->includedSupplyChainTradeLineItem = $includedSupplyChainTradeLineItem;
        return $this;
    }
    /**
     * Gets as applicableHeaderTradeAgreement
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeAgreementType|null
     */
    public function getApplicableHeaderTradeAgreement()
    {
        return $this->applicableHeaderTradeAgreement;
    }
    /**
     * Sets a new applicableHeaderTradeAgreement
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeAgreementType $applicableHeaderTradeAgreement
     * @return self
     */
    public function setApplicableHeaderTradeAgreement(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeAgreementType $applicableHeaderTradeAgreement)
    {
        $this->applicableHeaderTradeAgreement = $applicableHeaderTradeAgreement;
        return $this;
    }
    /**
     * Gets as applicableHeaderTradeDelivery
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeDeliveryType|null
     */
    public function getApplicableHeaderTradeDelivery()
    {
        return $this->applicableHeaderTradeDelivery;
    }
    /**
     * Sets a new applicableHeaderTradeDelivery
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeDeliveryType $applicableHeaderTradeDelivery
     * @return self
     */
    public function setApplicableHeaderTradeDelivery(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeDeliveryType $applicableHeaderTradeDelivery)
    {
        $this->applicableHeaderTradeDelivery = $applicableHeaderTradeDelivery;
        return $this;
    }
    /**
     * Gets as applicableHeaderTradeSettlement
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeSettlementType|null
     */
    public function getApplicableHeaderTradeSettlement()
    {
        return $this->applicableHeaderTradeSettlement;
    }
    /**
     * Sets a new applicableHeaderTradeSettlement
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeSettlementType $applicableHeaderTradeSettlement
     * @return self
     */
    public function setApplicableHeaderTradeSettlement(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\HeaderTradeSettlementType $applicableHeaderTradeSettlement)
    {
        $this->applicableHeaderTradeSettlement = $applicableHeaderTradeSettlement;
        return $this;
    }
}
