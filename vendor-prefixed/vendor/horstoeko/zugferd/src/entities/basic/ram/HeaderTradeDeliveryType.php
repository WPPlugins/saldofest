<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram;

/**
 * Class representing HeaderTradeDeliveryType
 *
 * XSD Type: HeaderTradeDeliveryType
 */
class HeaderTradeDeliveryType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePartyType|null $shipToTradeParty
     */
    private $shipToTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\SupplyChainEventType|null $actualDeliverySupplyChainEvent
     */
    private $actualDeliverySupplyChainEvent = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\ReferencedDocumentType|null $despatchAdviceReferencedDocument
     */
    private $despatchAdviceReferencedDocument = null;
    /**
     * Gets as shipToTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePartyType|null
     */
    public function getShipToTradeParty()
    {
        return $this->shipToTradeParty;
    }
    /**
     * Sets a new shipToTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePartyType|null $shipToTradeParty
     * @return self
     */
    public function setShipToTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePartyType $shipToTradeParty = null)
    {
        $this->shipToTradeParty = $shipToTradeParty;
        return $this;
    }
    /**
     * Gets as actualDeliverySupplyChainEvent
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\SupplyChainEventType|null
     */
    public function getActualDeliverySupplyChainEvent()
    {
        return $this->actualDeliverySupplyChainEvent;
    }
    /**
     * Sets a new actualDeliverySupplyChainEvent
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\SupplyChainEventType|null $actualDeliverySupplyChainEvent
     * @return self
     */
    public function setActualDeliverySupplyChainEvent(?\Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\SupplyChainEventType $actualDeliverySupplyChainEvent = null)
    {
        $this->actualDeliverySupplyChainEvent = $actualDeliverySupplyChainEvent;
        return $this;
    }
    /**
     * Gets as despatchAdviceReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\ReferencedDocumentType|null
     */
    public function getDespatchAdviceReferencedDocument()
    {
        return $this->despatchAdviceReferencedDocument;
    }
    /**
     * Sets a new despatchAdviceReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\ReferencedDocumentType|null $despatchAdviceReferencedDocument
     * @return self
     */
    public function setDespatchAdviceReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\ReferencedDocumentType $despatchAdviceReferencedDocument = null)
    {
        $this->despatchAdviceReferencedDocument = $despatchAdviceReferencedDocument;
        return $this;
    }
}
