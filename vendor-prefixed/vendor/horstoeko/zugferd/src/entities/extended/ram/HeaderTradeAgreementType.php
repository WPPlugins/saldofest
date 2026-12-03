<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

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
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $sellerTradeParty
     */
    private $sellerTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $buyerTradeParty
     */
    private $buyerTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $salesAgentTradeParty
     */
    private $salesAgentTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $buyerTaxRepresentativeTradeParty
     */
    private $buyerTaxRepresentativeTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $sellerTaxRepresentativeTradeParty
     */
    private $sellerTaxRepresentativeTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $productEndUserTradeParty
     */
    private $productEndUserTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeDeliveryTermsType|null $applicableTradeDeliveryTerms
     */
    private $applicableTradeDeliveryTerms = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $sellerOrderReferencedDocument
     */
    private $sellerOrderReferencedDocument = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $buyerOrderReferencedDocument
     */
    private $buyerOrderReferencedDocument = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $quotationReferencedDocument
     */
    private $quotationReferencedDocument = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $contractReferencedDocument
     */
    private $contractReferencedDocument = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType[] $additionalReferencedDocument
     */
    private $additionalReferencedDocument = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $buyerAgentTradeParty
     */
    private $buyerAgentTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ProcuringProjectType|null $specifiedProcuringProject
     */
    private $specifiedProcuringProject = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType[] $ultimateCustomerOrderReferencedDocument
     */
    private $ultimateCustomerOrderReferencedDocument = [];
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
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null
     */
    public function getSellerTradeParty()
    {
        return $this->sellerTradeParty;
    }
    /**
     * Sets a new sellerTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $sellerTradeParty
     * @return self
     */
    public function setSellerTradeParty(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $sellerTradeParty)
    {
        $this->sellerTradeParty = $sellerTradeParty;
        return $this;
    }
    /**
     * Gets as buyerTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null
     */
    public function getBuyerTradeParty()
    {
        return $this->buyerTradeParty;
    }
    /**
     * Sets a new buyerTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $buyerTradeParty
     * @return self
     */
    public function setBuyerTradeParty(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $buyerTradeParty)
    {
        $this->buyerTradeParty = $buyerTradeParty;
        return $this;
    }
    /**
     * Gets as salesAgentTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null
     */
    public function getSalesAgentTradeParty()
    {
        return $this->salesAgentTradeParty;
    }
    /**
     * Sets a new salesAgentTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $salesAgentTradeParty
     * @return self
     */
    public function setSalesAgentTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $salesAgentTradeParty = null)
    {
        $this->salesAgentTradeParty = $salesAgentTradeParty;
        return $this;
    }
    /**
     * Gets as buyerTaxRepresentativeTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null
     */
    public function getBuyerTaxRepresentativeTradeParty()
    {
        return $this->buyerTaxRepresentativeTradeParty;
    }
    /**
     * Sets a new buyerTaxRepresentativeTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $buyerTaxRepresentativeTradeParty
     * @return self
     */
    public function setBuyerTaxRepresentativeTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $buyerTaxRepresentativeTradeParty = null)
    {
        $this->buyerTaxRepresentativeTradeParty = $buyerTaxRepresentativeTradeParty;
        return $this;
    }
    /**
     * Gets as sellerTaxRepresentativeTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null
     */
    public function getSellerTaxRepresentativeTradeParty()
    {
        return $this->sellerTaxRepresentativeTradeParty;
    }
    /**
     * Sets a new sellerTaxRepresentativeTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $sellerTaxRepresentativeTradeParty
     * @return self
     */
    public function setSellerTaxRepresentativeTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $sellerTaxRepresentativeTradeParty = null)
    {
        $this->sellerTaxRepresentativeTradeParty = $sellerTaxRepresentativeTradeParty;
        return $this;
    }
    /**
     * Gets as productEndUserTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null
     */
    public function getProductEndUserTradeParty()
    {
        return $this->productEndUserTradeParty;
    }
    /**
     * Sets a new productEndUserTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $productEndUserTradeParty
     * @return self
     */
    public function setProductEndUserTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $productEndUserTradeParty = null)
    {
        $this->productEndUserTradeParty = $productEndUserTradeParty;
        return $this;
    }
    /**
     * Gets as applicableTradeDeliveryTerms
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeDeliveryTermsType|null
     */
    public function getApplicableTradeDeliveryTerms()
    {
        return $this->applicableTradeDeliveryTerms;
    }
    /**
     * Sets a new applicableTradeDeliveryTerms
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeDeliveryTermsType|null $applicableTradeDeliveryTerms
     * @return self
     */
    public function setApplicableTradeDeliveryTerms(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeDeliveryTermsType $applicableTradeDeliveryTerms = null)
    {
        $this->applicableTradeDeliveryTerms = $applicableTradeDeliveryTerms;
        return $this;
    }
    /**
     * Gets as sellerOrderReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null
     */
    public function getSellerOrderReferencedDocument()
    {
        return $this->sellerOrderReferencedDocument;
    }
    /**
     * Sets a new sellerOrderReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $sellerOrderReferencedDocument
     * @return self
     */
    public function setSellerOrderReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType $sellerOrderReferencedDocument = null)
    {
        $this->sellerOrderReferencedDocument = $sellerOrderReferencedDocument;
        return $this;
    }
    /**
     * Gets as buyerOrderReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null
     */
    public function getBuyerOrderReferencedDocument()
    {
        return $this->buyerOrderReferencedDocument;
    }
    /**
     * Sets a new buyerOrderReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $buyerOrderReferencedDocument
     * @return self
     */
    public function setBuyerOrderReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType $buyerOrderReferencedDocument = null)
    {
        $this->buyerOrderReferencedDocument = $buyerOrderReferencedDocument;
        return $this;
    }
    /**
     * Gets as quotationReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null
     */
    public function getQuotationReferencedDocument()
    {
        return $this->quotationReferencedDocument;
    }
    /**
     * Sets a new quotationReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $quotationReferencedDocument
     * @return self
     */
    public function setQuotationReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType $quotationReferencedDocument = null)
    {
        $this->quotationReferencedDocument = $quotationReferencedDocument;
        return $this;
    }
    /**
     * Gets as contractReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null
     */
    public function getContractReferencedDocument()
    {
        return $this->contractReferencedDocument;
    }
    /**
     * Sets a new contractReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $contractReferencedDocument
     * @return self
     */
    public function setContractReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType $contractReferencedDocument = null)
    {
        $this->contractReferencedDocument = $contractReferencedDocument;
        return $this;
    }
    /**
     * Adds as additionalReferencedDocument
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType $additionalReferencedDocument
     */
    public function addToAdditionalReferencedDocument(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType $additionalReferencedDocument)
    {
        $this->additionalReferencedDocument[] = $additionalReferencedDocument;
        return $this;
    }
    /**
     * isset additionalReferencedDocument
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetAdditionalReferencedDocument($index)
    {
        return isset($this->additionalReferencedDocument[$index]);
    }
    /**
     * unset additionalReferencedDocument
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetAdditionalReferencedDocument($index)
    {
        unset($this->additionalReferencedDocument[$index]);
    }
    /**
     * Gets as additionalReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType[]
     */
    public function getAdditionalReferencedDocument()
    {
        return $this->additionalReferencedDocument;
    }
    /**
     * Sets a new additionalReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType[]|null $additionalReferencedDocument
     * @return self
     */
    public function setAdditionalReferencedDocument(?array $additionalReferencedDocument = null)
    {
        $this->additionalReferencedDocument = $additionalReferencedDocument;
        return $this;
    }
    /**
     * Gets as buyerAgentTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null
     */
    public function getBuyerAgentTradeParty()
    {
        return $this->buyerAgentTradeParty;
    }
    /**
     * Sets a new buyerAgentTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $buyerAgentTradeParty
     * @return self
     */
    public function setBuyerAgentTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $buyerAgentTradeParty = null)
    {
        $this->buyerAgentTradeParty = $buyerAgentTradeParty;
        return $this;
    }
    /**
     * Gets as specifiedProcuringProject
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ProcuringProjectType|null
     */
    public function getSpecifiedProcuringProject()
    {
        return $this->specifiedProcuringProject;
    }
    /**
     * Sets a new specifiedProcuringProject
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ProcuringProjectType|null $specifiedProcuringProject
     * @return self
     */
    public function setSpecifiedProcuringProject(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ProcuringProjectType $specifiedProcuringProject = null)
    {
        $this->specifiedProcuringProject = $specifiedProcuringProject;
        return $this;
    }
    /**
     * Adds as ultimateCustomerOrderReferencedDocument
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType $ultimateCustomerOrderReferencedDocument
     */
    public function addToUltimateCustomerOrderReferencedDocument(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType $ultimateCustomerOrderReferencedDocument)
    {
        $this->ultimateCustomerOrderReferencedDocument[] = $ultimateCustomerOrderReferencedDocument;
        return $this;
    }
    /**
     * isset ultimateCustomerOrderReferencedDocument
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetUltimateCustomerOrderReferencedDocument($index)
    {
        return isset($this->ultimateCustomerOrderReferencedDocument[$index]);
    }
    /**
     * unset ultimateCustomerOrderReferencedDocument
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetUltimateCustomerOrderReferencedDocument($index)
    {
        unset($this->ultimateCustomerOrderReferencedDocument[$index]);
    }
    /**
     * Gets as ultimateCustomerOrderReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType[]
     */
    public function getUltimateCustomerOrderReferencedDocument()
    {
        return $this->ultimateCustomerOrderReferencedDocument;
    }
    /**
     * Sets a new ultimateCustomerOrderReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType[]|null $ultimateCustomerOrderReferencedDocument
     * @return self
     */
    public function setUltimateCustomerOrderReferencedDocument(?array $ultimateCustomerOrderReferencedDocument = null)
    {
        $this->ultimateCustomerOrderReferencedDocument = $ultimateCustomerOrderReferencedDocument;
        return $this;
    }
}
