<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram;

/**
 * Class representing HeaderTradeSettlementType
 *
 * XSD Type: HeaderTradeSettlementType
 */
class HeaderTradeSettlementType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null $creditorReferenceID
     */
    private $creditorReferenceID = null;
    /**
     * @var string|null $paymentReference
     */
    private $paymentReference = null;
    /**
     * @var string|null $taxCurrencyCode
     */
    private $taxCurrencyCode = null;
    /**
     * @var string|null $invoiceCurrencyCode
     */
    private $invoiceCurrencyCode = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null $payeeTradeParty
     */
    private $payeeTradeParty = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeSettlementPaymentMeansType[] $specifiedTradeSettlementPaymentMeans
     */
    private $specifiedTradeSettlementPaymentMeans = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeTaxType[] $applicableTradeTax
     */
    private $applicableTradeTax = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\SpecifiedPeriodType|null $billingSpecifiedPeriod
     */
    private $billingSpecifiedPeriod = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeAllowanceChargeType[] $specifiedTradeAllowanceCharge
     */
    private $specifiedTradeAllowanceCharge = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePaymentTermsType|null $specifiedTradePaymentTerms
     */
    private $specifiedTradePaymentTerms = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeSettlementHeaderMonetarySummationType|null $specifiedTradeSettlementHeaderMonetarySummation
     */
    private $specifiedTradeSettlementHeaderMonetarySummation = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType[] $invoiceReferencedDocument
     */
    private $invoiceReferencedDocument = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeAccountingAccountType|null $receivableSpecifiedTradeAccountingAccount
     */
    private $receivableSpecifiedTradeAccountingAccount = null;
    /**
     * Gets as creditorReferenceID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null
     */
    public function getCreditorReferenceID()
    {
        return $this->creditorReferenceID;
    }
    /**
     * Sets a new creditorReferenceID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null $creditorReferenceID
     * @return self
     */
    public function setCreditorReferenceID(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType $creditorReferenceID = null)
    {
        $this->creditorReferenceID = $creditorReferenceID;
        return $this;
    }
    /**
     * Gets as paymentReference
     *
     * @return string|null
     */
    public function getPaymentReference()
    {
        return $this->paymentReference;
    }
    /**
     * Sets a new paymentReference
     *
     * @param  string $paymentReference
     * @return self
     */
    public function setPaymentReference($paymentReference)
    {
        $this->paymentReference = $paymentReference;
        return $this;
    }
    /**
     * Gets as taxCurrencyCode
     *
     * @return string|null
     */
    public function getTaxCurrencyCode()
    {
        return $this->taxCurrencyCode;
    }
    /**
     * Sets a new taxCurrencyCode
     *
     * @param  string $taxCurrencyCode
     * @return self
     */
    public function setTaxCurrencyCode($taxCurrencyCode)
    {
        $this->taxCurrencyCode = $taxCurrencyCode;
        return $this;
    }
    /**
     * Gets as invoiceCurrencyCode
     *
     * @return string|null
     */
    public function getInvoiceCurrencyCode()
    {
        return $this->invoiceCurrencyCode;
    }
    /**
     * Sets a new invoiceCurrencyCode
     *
     * @param  string $invoiceCurrencyCode
     * @return self
     */
    public function setInvoiceCurrencyCode($invoiceCurrencyCode)
    {
        $this->invoiceCurrencyCode = $invoiceCurrencyCode;
        return $this;
    }
    /**
     * Gets as payeeTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null
     */
    public function getPayeeTradeParty()
    {
        return $this->payeeTradeParty;
    }
    /**
     * Sets a new payeeTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType|null $payeeTradeParty
     * @return self
     */
    public function setPayeeTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePartyType $payeeTradeParty = null)
    {
        $this->payeeTradeParty = $payeeTradeParty;
        return $this;
    }
    /**
     * Adds as specifiedTradeSettlementPaymentMeans
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeSettlementPaymentMeansType $specifiedTradeSettlementPaymentMeans
     */
    public function addToSpecifiedTradeSettlementPaymentMeans(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeSettlementPaymentMeansType $specifiedTradeSettlementPaymentMeans)
    {
        $this->specifiedTradeSettlementPaymentMeans[] = $specifiedTradeSettlementPaymentMeans;
        return $this;
    }
    /**
     * isset specifiedTradeSettlementPaymentMeans
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetSpecifiedTradeSettlementPaymentMeans($index)
    {
        return isset($this->specifiedTradeSettlementPaymentMeans[$index]);
    }
    /**
     * unset specifiedTradeSettlementPaymentMeans
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetSpecifiedTradeSettlementPaymentMeans($index)
    {
        unset($this->specifiedTradeSettlementPaymentMeans[$index]);
    }
    /**
     * Gets as specifiedTradeSettlementPaymentMeans
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeSettlementPaymentMeansType[]
     */
    public function getSpecifiedTradeSettlementPaymentMeans()
    {
        return $this->specifiedTradeSettlementPaymentMeans;
    }
    /**
     * Sets a new specifiedTradeSettlementPaymentMeans
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeSettlementPaymentMeansType[]|null $specifiedTradeSettlementPaymentMeans
     * @return self
     */
    public function setSpecifiedTradeSettlementPaymentMeans(?array $specifiedTradeSettlementPaymentMeans = null)
    {
        $this->specifiedTradeSettlementPaymentMeans = $specifiedTradeSettlementPaymentMeans;
        return $this;
    }
    /**
     * Adds as applicableTradeTax
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeTaxType $applicableTradeTax
     */
    public function addToApplicableTradeTax(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeTaxType $applicableTradeTax)
    {
        $this->applicableTradeTax[] = $applicableTradeTax;
        return $this;
    }
    /**
     * isset applicableTradeTax
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetApplicableTradeTax($index)
    {
        return isset($this->applicableTradeTax[$index]);
    }
    /**
     * unset applicableTradeTax
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetApplicableTradeTax($index)
    {
        unset($this->applicableTradeTax[$index]);
    }
    /**
     * Gets as applicableTradeTax
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeTaxType[]
     */
    public function getApplicableTradeTax()
    {
        return $this->applicableTradeTax;
    }
    /**
     * Sets a new applicableTradeTax
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeTaxType[] $applicableTradeTax
     * @return self
     */
    public function setApplicableTradeTax(array $applicableTradeTax)
    {
        $this->applicableTradeTax = $applicableTradeTax;
        return $this;
    }
    /**
     * Gets as billingSpecifiedPeriod
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\SpecifiedPeriodType|null
     */
    public function getBillingSpecifiedPeriod()
    {
        return $this->billingSpecifiedPeriod;
    }
    /**
     * Sets a new billingSpecifiedPeriod
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\SpecifiedPeriodType|null $billingSpecifiedPeriod
     * @return self
     */
    public function setBillingSpecifiedPeriod(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\SpecifiedPeriodType $billingSpecifiedPeriod = null)
    {
        $this->billingSpecifiedPeriod = $billingSpecifiedPeriod;
        return $this;
    }
    /**
     * Adds as specifiedTradeAllowanceCharge
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeAllowanceChargeType $specifiedTradeAllowanceCharge
     */
    public function addToSpecifiedTradeAllowanceCharge(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeAllowanceChargeType $specifiedTradeAllowanceCharge)
    {
        $this->specifiedTradeAllowanceCharge[] = $specifiedTradeAllowanceCharge;
        return $this;
    }
    /**
     * isset specifiedTradeAllowanceCharge
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetSpecifiedTradeAllowanceCharge($index)
    {
        return isset($this->specifiedTradeAllowanceCharge[$index]);
    }
    /**
     * unset specifiedTradeAllowanceCharge
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetSpecifiedTradeAllowanceCharge($index)
    {
        unset($this->specifiedTradeAllowanceCharge[$index]);
    }
    /**
     * Gets as specifiedTradeAllowanceCharge
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeAllowanceChargeType[]
     */
    public function getSpecifiedTradeAllowanceCharge()
    {
        return $this->specifiedTradeAllowanceCharge;
    }
    /**
     * Sets a new specifiedTradeAllowanceCharge
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeAllowanceChargeType[]|null $specifiedTradeAllowanceCharge
     * @return self
     */
    public function setSpecifiedTradeAllowanceCharge(?array $specifiedTradeAllowanceCharge = null)
    {
        $this->specifiedTradeAllowanceCharge = $specifiedTradeAllowanceCharge;
        return $this;
    }
    /**
     * Gets as specifiedTradePaymentTerms
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePaymentTermsType|null
     */
    public function getSpecifiedTradePaymentTerms()
    {
        return $this->specifiedTradePaymentTerms;
    }
    /**
     * Sets a new specifiedTradePaymentTerms
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePaymentTermsType|null $specifiedTradePaymentTerms
     * @return self
     */
    public function setSpecifiedTradePaymentTerms(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradePaymentTermsType $specifiedTradePaymentTerms = null)
    {
        $this->specifiedTradePaymentTerms = $specifiedTradePaymentTerms;
        return $this;
    }
    /**
     * Gets as specifiedTradeSettlementHeaderMonetarySummation
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeSettlementHeaderMonetarySummationType|null
     */
    public function getSpecifiedTradeSettlementHeaderMonetarySummation()
    {
        return $this->specifiedTradeSettlementHeaderMonetarySummation;
    }
    /**
     * Sets a new specifiedTradeSettlementHeaderMonetarySummation
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeSettlementHeaderMonetarySummationType $specifiedTradeSettlementHeaderMonetarySummation
     * @return self
     */
    public function setSpecifiedTradeSettlementHeaderMonetarySummation(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeSettlementHeaderMonetarySummationType $specifiedTradeSettlementHeaderMonetarySummation)
    {
        $this->specifiedTradeSettlementHeaderMonetarySummation = $specifiedTradeSettlementHeaderMonetarySummation;
        return $this;
    }
    /**
     * Adds as invoiceReferencedDocument
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType $invoiceReferencedDocument
     */
    public function addToInvoiceReferencedDocument(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType $invoiceReferencedDocument)
    {
        $this->invoiceReferencedDocument[] = $invoiceReferencedDocument;
        return $this;
    }
    /**
     * isset invoiceReferencedDocument
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetInvoiceReferencedDocument($index)
    {
        return isset($this->invoiceReferencedDocument[$index]);
    }
    /**
     * unset invoiceReferencedDocument
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetInvoiceReferencedDocument($index)
    {
        unset($this->invoiceReferencedDocument[$index]);
    }
    /**
     * Gets as invoiceReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType[]
     */
    public function getInvoiceReferencedDocument()
    {
        return $this->invoiceReferencedDocument;
    }
    /**
     * Sets a new invoiceReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\ReferencedDocumentType[]|null $invoiceReferencedDocument
     * @return self
     */
    public function setInvoiceReferencedDocument(?array $invoiceReferencedDocument = null)
    {
        $this->invoiceReferencedDocument = $invoiceReferencedDocument;
        return $this;
    }
    /**
     * Gets as receivableSpecifiedTradeAccountingAccount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeAccountingAccountType|null
     */
    public function getReceivableSpecifiedTradeAccountingAccount()
    {
        return $this->receivableSpecifiedTradeAccountingAccount;
    }
    /**
     * Sets a new receivableSpecifiedTradeAccountingAccount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeAccountingAccountType|null $receivableSpecifiedTradeAccountingAccount
     * @return self
     */
    public function setReceivableSpecifiedTradeAccountingAccount(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\TradeAccountingAccountType $receivableSpecifiedTradeAccountingAccount = null)
    {
        $this->receivableSpecifiedTradeAccountingAccount = $receivableSpecifiedTradeAccountingAccount;
        return $this;
    }
}
