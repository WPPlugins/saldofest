<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram;

/**
 * Class representing ReferencedDocumentType
 *
 * XSD Type: ReferencedDocumentType
 */
class ReferencedDocumentType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null $issuerAssignedID
     */
    private $issuerAssignedID = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\qdt\FormattedDateTimeType|null $formattedIssueDateTime
     */
    private $formattedIssueDateTime = null;
    /**
     * Gets as issuerAssignedID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null
     */
    public function getIssuerAssignedID()
    {
        return $this->issuerAssignedID;
    }
    /**
     * Sets a new issuerAssignedID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType $issuerAssignedID
     * @return self
     */
    public function setIssuerAssignedID(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType $issuerAssignedID)
    {
        $this->issuerAssignedID = $issuerAssignedID;
        return $this;
    }
    /**
     * Gets as formattedIssueDateTime
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\qdt\FormattedDateTimeType|null
     */
    public function getFormattedIssueDateTime()
    {
        return $this->formattedIssueDateTime;
    }
    /**
     * Sets a new formattedIssueDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\qdt\FormattedDateTimeType|null $formattedIssueDateTime
     * @return self
     */
    public function setFormattedIssueDateTime(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\qdt\FormattedDateTimeType $formattedIssueDateTime = null)
    {
        $this->formattedIssueDateTime = $formattedIssueDateTime;
        return $this;
    }
}
