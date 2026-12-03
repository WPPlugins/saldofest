<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram;

/**
 * Class representing ReferencedDocumentType
 *
 * XSD Type: ReferencedDocumentType
 */
class ReferencedDocumentType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType|null $issuerAssignedID
     */
    private $issuerAssignedID = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\qdt\FormattedDateTimeType|null $formattedIssueDateTime
     */
    private $formattedIssueDateTime = null;
    /**
     * Gets as issuerAssignedID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType|null
     */
    public function getIssuerAssignedID()
    {
        return $this->issuerAssignedID;
    }
    /**
     * Sets a new issuerAssignedID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType $issuerAssignedID
     * @return self
     */
    public function setIssuerAssignedID(\Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType $issuerAssignedID)
    {
        $this->issuerAssignedID = $issuerAssignedID;
        return $this;
    }
    /**
     * Gets as formattedIssueDateTime
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\qdt\FormattedDateTimeType|null
     */
    public function getFormattedIssueDateTime()
    {
        return $this->formattedIssueDateTime;
    }
    /**
     * Sets a new formattedIssueDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\qdt\FormattedDateTimeType|null $formattedIssueDateTime
     * @return self
     */
    public function setFormattedIssueDateTime(?\Saldofest\Vendor\horstoeko\zugferd\entities\basic\qdt\FormattedDateTimeType $formattedIssueDateTime = null)
    {
        $this->formattedIssueDateTime = $formattedIssueDateTime;
        return $this;
    }
}
