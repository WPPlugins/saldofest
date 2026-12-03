<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing LineTradeAgreementType
 *
 * XSD Type: LineTradeAgreementType
 */
class LineTradeAgreementType
{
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
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePriceType|null $grossPriceProductTradePrice
     */
    private $grossPriceProductTradePrice = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePriceType|null $netPriceProductTradePrice
     */
    private $netPriceProductTradePrice = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $itemSellerTradeParty
     */
    private $itemSellerTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType[] $ultimateCustomerOrderReferencedDocument
     */
    private $ultimateCustomerOrderReferencedDocument = [];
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
     * Gets as grossPriceProductTradePrice
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePriceType|null
     */
    public function getGrossPriceProductTradePrice()
    {
        return $this->grossPriceProductTradePrice;
    }
    /**
     * Sets a new grossPriceProductTradePrice
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePriceType|null $grossPriceProductTradePrice
     * @return self
     */
    public function setGrossPriceProductTradePrice(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePriceType $grossPriceProductTradePrice = null)
    {
        $this->grossPriceProductTradePrice = $grossPriceProductTradePrice;
        return $this;
    }
    /**
     * Gets as netPriceProductTradePrice
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePriceType|null
     */
    public function getNetPriceProductTradePrice()
    {
        return $this->netPriceProductTradePrice;
    }
    /**
     * Sets a new netPriceProductTradePrice
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePriceType|null $netPriceProductTradePrice
     * @return self
     */
    public function setNetPriceProductTradePrice(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePriceType $netPriceProductTradePrice = null)
    {
        $this->netPriceProductTradePrice = $netPriceProductTradePrice;
        return $this;
    }
    /**
     * Gets as itemSellerTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null
     */
    public function getItemSellerTradeParty()
    {
        return $this->itemSellerTradeParty;
    }
    /**
     * Sets a new itemSellerTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $itemSellerTradeParty
     * @return self
     */
    public function setItemSellerTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $itemSellerTradeParty = null)
    {
        $this->itemSellerTradeParty = $itemSellerTradeParty;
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
