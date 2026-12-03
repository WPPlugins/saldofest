<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram;

/**
 * Class representing ReferencedDocumentType
 *
 * XSD Type: ReferencedDocumentType
 */
class ReferencedDocumentType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType|null $issuerAssignedID
     */
    private $issuerAssignedID = null;
    /**
     * Gets as issuerAssignedID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType|null
     */
    public function getIssuerAssignedID()
    {
        return $this->issuerAssignedID;
    }
    /**
     * Sets a new issuerAssignedID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType $issuerAssignedID
     * @return self
     */
    public function setIssuerAssignedID(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType $issuerAssignedID)
    {
        $this->issuerAssignedID = $issuerAssignedID;
        return $this;
    }
}
