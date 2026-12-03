<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing HeaderTradeDeliveryType
 *
 * XSD Type: HeaderTradeDeliveryType
 */
class HeaderTradeDeliveryType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePartyType|null $shipToTradeParty
     */
    private $shipToTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\SupplyChainEventType|null $actualDeliverySupplyChainEvent
     */
    private $actualDeliverySupplyChainEvent = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null $despatchAdviceReferencedDocument
     */
    private $despatchAdviceReferencedDocument = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null $receivingAdviceReferencedDocument
     */
    private $receivingAdviceReferencedDocument = null;
    /**
     * Gets as shipToTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePartyType|null
     */
    public function getShipToTradeParty()
    {
        return $this->shipToTradeParty;
    }
    /**
     * Sets a new shipToTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePartyType|null $shipToTradeParty
     * @return self
     */
    public function setShipToTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePartyType $shipToTradeParty = null)
    {
        $this->shipToTradeParty = $shipToTradeParty;
        return $this;
    }
    /**
     * Gets as actualDeliverySupplyChainEvent
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\SupplyChainEventType|null
     */
    public function getActualDeliverySupplyChainEvent()
    {
        return $this->actualDeliverySupplyChainEvent;
    }
    /**
     * Sets a new actualDeliverySupplyChainEvent
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\SupplyChainEventType|null $actualDeliverySupplyChainEvent
     * @return self
     */
    public function setActualDeliverySupplyChainEvent(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\SupplyChainEventType $actualDeliverySupplyChainEvent = null)
    {
        $this->actualDeliverySupplyChainEvent = $actualDeliverySupplyChainEvent;
        return $this;
    }
    /**
     * Gets as despatchAdviceReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null
     */
    public function getDespatchAdviceReferencedDocument()
    {
        return $this->despatchAdviceReferencedDocument;
    }
    /**
     * Sets a new despatchAdviceReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null $despatchAdviceReferencedDocument
     * @return self
     */
    public function setDespatchAdviceReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType $despatchAdviceReferencedDocument = null)
    {
        $this->despatchAdviceReferencedDocument = $despatchAdviceReferencedDocument;
        return $this;
    }
    /**
     * Gets as receivingAdviceReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null
     */
    public function getReceivingAdviceReferencedDocument()
    {
        return $this->receivingAdviceReferencedDocument;
    }
    /**
     * Sets a new receivingAdviceReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null $receivingAdviceReferencedDocument
     * @return self
     */
    public function setReceivingAdviceReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType $receivingAdviceReferencedDocument = null)
    {
        $this->receivingAdviceReferencedDocument = $receivingAdviceReferencedDocument;
        return $this;
    }
}
