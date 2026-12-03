<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram;

/**
 * Class representing ExchangedDocumentType
 *
 * XSD Type: ExchangedDocumentType
 */
class ExchangedDocumentType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType|null $iD
     */
    private $iD = null;
    /**
     * @var string|null $typeCode
     */
    private $typeCode = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\DateTimeType|null $issueDateTime
     */
    private $issueDateTime = null;
    /**
     * Gets as iD
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType|null
     */
    public function getID()
    {
        return $this->iD;
    }
    /**
     * Sets a new iD
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType $iD
     * @return self
     */
    public function setID(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType $iD)
    {
        $this->iD = $iD;
        return $this;
    }
    /**
     * Gets as typeCode
     *
     * @return string|null
     */
    public function getTypeCode()
    {
        return $this->typeCode;
    }
    /**
     * Sets a new typeCode
     *
     * @param  string $typeCode
     * @return self
     */
    public function setTypeCode($typeCode)
    {
        $this->typeCode = $typeCode;
        return $this;
    }
    /**
     * Gets as issueDateTime
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\DateTimeType|null
     */
    public function getIssueDateTime()
    {
        return $this->issueDateTime;
    }
    /**
     * Sets a new issueDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\DateTimeType $issueDateTime
     * @return self
     */
    public function setIssueDateTime(\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\DateTimeType $issueDateTime)
    {
        $this->issueDateTime = $issueDateTime;
        return $this;
    }
}
