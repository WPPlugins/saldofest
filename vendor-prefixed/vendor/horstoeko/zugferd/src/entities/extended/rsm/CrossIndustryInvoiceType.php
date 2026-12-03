<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\rsm;

/**
 * Class representing CrossIndustryInvoiceType
 *
 * XSD Type: CrossIndustryInvoiceType
 */
class CrossIndustryInvoiceType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ExchangedDocumentContextType|null $exchangedDocumentContext
     */
    private $exchangedDocumentContext = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ExchangedDocumentType|null $exchangedDocument
     */
    private $exchangedDocument = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\SupplyChainTradeTransactionType|null $supplyChainTradeTransaction
     */
    private $supplyChainTradeTransaction = null;
    /**
     * Gets as exchangedDocumentContext
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ExchangedDocumentContextType|null
     */
    public function getExchangedDocumentContext()
    {
        return $this->exchangedDocumentContext;
    }
    /**
     * Sets a new exchangedDocumentContext
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ExchangedDocumentContextType $exchangedDocumentContext
     * @return self
     */
    public function setExchangedDocumentContext(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ExchangedDocumentContextType $exchangedDocumentContext)
    {
        $this->exchangedDocumentContext = $exchangedDocumentContext;
        return $this;
    }
    /**
     * Gets as exchangedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ExchangedDocumentType|null
     */
    public function getExchangedDocument()
    {
        return $this->exchangedDocument;
    }
    /**
     * Sets a new exchangedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ExchangedDocumentType $exchangedDocument
     * @return self
     */
    public function setExchangedDocument(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ExchangedDocumentType $exchangedDocument)
    {
        $this->exchangedDocument = $exchangedDocument;
        return $this;
    }
    /**
     * Gets as supplyChainTradeTransaction
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\SupplyChainTradeTransactionType|null
     */
    public function getSupplyChainTradeTransaction()
    {
        return $this->supplyChainTradeTransaction;
    }
    /**
     * Sets a new supplyChainTradeTransaction
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\SupplyChainTradeTransactionType $supplyChainTradeTransaction
     * @return self
     */
    public function setSupplyChainTradeTransaction(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\SupplyChainTradeTransactionType $supplyChainTradeTransaction)
    {
        $this->supplyChainTradeTransaction = $supplyChainTradeTransaction;
        return $this;
    }
}
