<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram;

/**
 * Class representing HeaderTradeAgreementType
 *
 * XSD Type: HeaderTradeAgreementType
 */
class HeaderTradeAgreementType
{
    /**
     * @var string|null $buyerReference
     */
    private $buyerReference = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null $sellerTradeParty
     */
    private $sellerTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null $buyerTradeParty
     */
    private $buyerTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null $sellerTaxRepresentativeTradeParty
     */
    private $sellerTaxRepresentativeTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType|null $buyerOrderReferencedDocument
     */
    private $buyerOrderReferencedDocument = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType|null $contractReferencedDocument
     */
    private $contractReferencedDocument = null;
    /**
     * Gets as buyerReference
     *
     * @return string|null
     */
    public function getBuyerReference()
    {
        return $this->buyerReference;
    }
    /**
     * Sets a new buyerReference
     *
     * @param  string $buyerReference
     * @return self
     */
    public function setBuyerReference($buyerReference)
    {
        $this->buyerReference = $buyerReference;
        return $this;
    }
    /**
     * Gets as sellerTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null
     */
    public function getSellerTradeParty()
    {
        return $this->sellerTradeParty;
    }
    /**
     * Sets a new sellerTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType $sellerTradeParty
     * @return self
     */
    public function setSellerTradeParty(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType $sellerTradeParty)
    {
        $this->sellerTradeParty = $sellerTradeParty;
        return $this;
    }
    /**
     * Gets as buyerTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null
     */
    public function getBuyerTradeParty()
    {
        return $this->buyerTradeParty;
    }
    /**
     * Sets a new buyerTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType $buyerTradeParty
     * @return self
     */
    public function setBuyerTradeParty(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType $buyerTradeParty)
    {
        $this->buyerTradeParty = $buyerTradeParty;
        return $this;
    }
    /**
     * Gets as sellerTaxRepresentativeTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null
     */
    public function getSellerTaxRepresentativeTradeParty()
    {
        return $this->sellerTaxRepresentativeTradeParty;
    }
    /**
     * Sets a new sellerTaxRepresentativeTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null $sellerTaxRepresentativeTradeParty
     * @return self
     */
    public function setSellerTaxRepresentativeTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType $sellerTaxRepresentativeTradeParty = null)
    {
        $this->sellerTaxRepresentativeTradeParty = $sellerTaxRepresentativeTradeParty;
        return $this;
    }
    /**
     * Gets as buyerOrderReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType|null
     */
    public function getBuyerOrderReferencedDocument()
    {
        return $this->buyerOrderReferencedDocument;
    }
    /**
     * Sets a new buyerOrderReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType|null $buyerOrderReferencedDocument
     * @return self
     */
    public function setBuyerOrderReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType $buyerOrderReferencedDocument = null)
    {
        $this->buyerOrderReferencedDocument = $buyerOrderReferencedDocument;
        return $this;
    }
    /**
     * Gets as contractReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType|null
     */
    public function getContractReferencedDocument()
    {
        return $this->contractReferencedDocument;
    }
    /**
     * Sets a new contractReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType|null $contractReferencedDocument
     * @return self
     */
    public function setContractReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType $contractReferencedDocument = null)
    {
        $this->contractReferencedDocument = $contractReferencedDocument;
        return $this;
    }
}
