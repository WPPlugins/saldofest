<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing AdvancePaymentType
 *
 * XSD Type: AdvancePaymentType
 */
class AdvancePaymentType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $paidAmount
     */
    private $paidAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\qdt\FormattedDateTimeType|null $formattedReceivedDateTime
     */
    private $formattedReceivedDateTime = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeTaxType[] $includedTradeTax
     */
    private $includedTradeTax = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $invoiceSpecifiedReferencedDocument
     */
    private $invoiceSpecifiedReferencedDocument = null;
    /**
     * Gets as paidAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getPaidAmount()
    {
        return $this->paidAmount;
    }
    /**
     * Sets a new paidAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $paidAmount
     * @return self
     */
    public function setPaidAmount(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $paidAmount)
    {
        $this->paidAmount = $paidAmount;
        return $this;
    }
    /**
     * Gets as formattedReceivedDateTime
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\qdt\FormattedDateTimeType|null
     */
    public function getFormattedReceivedDateTime()
    {
        return $this->formattedReceivedDateTime;
    }
    /**
     * Sets a new formattedReceivedDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\qdt\FormattedDateTimeType|null $formattedReceivedDateTime
     * @return self
     */
    public function setFormattedReceivedDateTime(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\qdt\FormattedDateTimeType $formattedReceivedDateTime = null)
    {
        $this->formattedReceivedDateTime = $formattedReceivedDateTime;
        return $this;
    }
    /**
     * Adds as includedTradeTax
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeTaxType $includedTradeTax
     */
    public function addToIncludedTradeTax(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeTaxType $includedTradeTax)
    {
        $this->includedTradeTax[] = $includedTradeTax;
        return $this;
    }
    /**
     * isset includedTradeTax
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetIncludedTradeTax($index)
    {
        return isset($this->includedTradeTax[$index]);
    }
    /**
     * unset includedTradeTax
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetIncludedTradeTax($index)
    {
        unset($this->includedTradeTax[$index]);
    }
    /**
     * Gets as includedTradeTax
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeTaxType[]
     */
    public function getIncludedTradeTax()
    {
        return $this->includedTradeTax;
    }
    /**
     * Sets a new includedTradeTax
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeTaxType[] $includedTradeTax
     * @return self
     */
    public function setIncludedTradeTax(array $includedTradeTax)
    {
        $this->includedTradeTax = $includedTradeTax;
        return $this;
    }
    /**
     * Gets as invoiceSpecifiedReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null
     */
    public function getInvoiceSpecifiedReferencedDocument()
    {
        return $this->invoiceSpecifiedReferencedDocument;
    }
    /**
     * Sets a new invoiceSpecifiedReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType|null $invoiceSpecifiedReferencedDocument
     * @return self
     */
    public function setInvoiceSpecifiedReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\ReferencedDocumentType $invoiceSpecifiedReferencedDocument = null)
    {
        $this->invoiceSpecifiedReferencedDocument = $invoiceSpecifiedReferencedDocument;
        return $this;
    }
}
