<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing LineTradeSettlementType
 *
 * XSD Type: LineTradeSettlementType
 */
class LineTradeSettlementType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeTaxType|null $applicableTradeTax
     */
    private $applicableTradeTax = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\SpecifiedPeriodType|null $billingSpecifiedPeriod
     */
    private $billingSpecifiedPeriod = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAllowanceChargeType[] $specifiedTradeAllowanceCharge
     */
    private $specifiedTradeAllowanceCharge = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeSettlementLineMonetarySummationType|null $specifiedTradeSettlementLineMonetarySummation
     */
    private $specifiedTradeSettlementLineMonetarySummation = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null $additionalReferencedDocument
     */
    private $additionalReferencedDocument = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAccountingAccountType|null $receivableSpecifiedTradeAccountingAccount
     */
    private $receivableSpecifiedTradeAccountingAccount = null;
    /**
     * Gets as applicableTradeTax
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeTaxType|null
     */
    public function getApplicableTradeTax()
    {
        return $this->applicableTradeTax;
    }
    /**
     * Sets a new applicableTradeTax
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeTaxType $applicableTradeTax
     * @return self
     */
    public function setApplicableTradeTax(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeTaxType $applicableTradeTax)
    {
        $this->applicableTradeTax = $applicableTradeTax;
        return $this;
    }
    /**
     * Gets as billingSpecifiedPeriod
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\SpecifiedPeriodType|null
     */
    public function getBillingSpecifiedPeriod()
    {
        return $this->billingSpecifiedPeriod;
    }
    /**
     * Sets a new billingSpecifiedPeriod
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\SpecifiedPeriodType|null $billingSpecifiedPeriod
     * @return self
     */
    public function setBillingSpecifiedPeriod(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\SpecifiedPeriodType $billingSpecifiedPeriod = null)
    {
        $this->billingSpecifiedPeriod = $billingSpecifiedPeriod;
        return $this;
    }
    /**
     * Adds as specifiedTradeAllowanceCharge
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAllowanceChargeType $specifiedTradeAllowanceCharge
     */
    public function addToSpecifiedTradeAllowanceCharge(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAllowanceChargeType $specifiedTradeAllowanceCharge)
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
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAllowanceChargeType[]
     */
    public function getSpecifiedTradeAllowanceCharge()
    {
        return $this->specifiedTradeAllowanceCharge;
    }
    /**
     * Sets a new specifiedTradeAllowanceCharge
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAllowanceChargeType[]|null $specifiedTradeAllowanceCharge
     * @return self
     */
    public function setSpecifiedTradeAllowanceCharge(?array $specifiedTradeAllowanceCharge = null)
    {
        $this->specifiedTradeAllowanceCharge = $specifiedTradeAllowanceCharge;
        return $this;
    }
    /**
     * Gets as specifiedTradeSettlementLineMonetarySummation
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeSettlementLineMonetarySummationType|null
     */
    public function getSpecifiedTradeSettlementLineMonetarySummation()
    {
        return $this->specifiedTradeSettlementLineMonetarySummation;
    }
    /**
     * Sets a new specifiedTradeSettlementLineMonetarySummation
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeSettlementLineMonetarySummationType $specifiedTradeSettlementLineMonetarySummation
     * @return self
     */
    public function setSpecifiedTradeSettlementLineMonetarySummation(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeSettlementLineMonetarySummationType $specifiedTradeSettlementLineMonetarySummation)
    {
        $this->specifiedTradeSettlementLineMonetarySummation = $specifiedTradeSettlementLineMonetarySummation;
        return $this;
    }
    /**
     * Gets as additionalReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null
     */
    public function getAdditionalReferencedDocument()
    {
        return $this->additionalReferencedDocument;
    }
    /**
     * Sets a new additionalReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null $additionalReferencedDocument
     * @return self
     */
    public function setAdditionalReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType $additionalReferencedDocument = null)
    {
        $this->additionalReferencedDocument = $additionalReferencedDocument;
        return $this;
    }
    /**
     * Gets as receivableSpecifiedTradeAccountingAccount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAccountingAccountType|null
     */
    public function getReceivableSpecifiedTradeAccountingAccount()
    {
        return $this->receivableSpecifiedTradeAccountingAccount;
    }
    /**
     * Sets a new receivableSpecifiedTradeAccountingAccount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAccountingAccountType|null $receivableSpecifiedTradeAccountingAccount
     * @return self
     */
    public function setReceivableSpecifiedTradeAccountingAccount(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradeAccountingAccountType $receivableSpecifiedTradeAccountingAccount = null)
    {
        $this->receivableSpecifiedTradeAccountingAccount = $receivableSpecifiedTradeAccountingAccount;
        return $this;
    }
}
