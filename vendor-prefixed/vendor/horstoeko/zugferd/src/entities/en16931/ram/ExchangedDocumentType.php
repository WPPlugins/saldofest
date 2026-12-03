<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing ExchangedDocumentType
 *
 * XSD Type: ExchangedDocumentType
 */
class ExchangedDocumentType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\IDType|null $iD
     */
    private $iD = null;
    /**
     * @var string|null $typeCode
     */
    private $typeCode = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType|null $issueDateTime
     */
    private $issueDateTime = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\NoteType[] $includedNote
     */
    private $includedNote = [];
    /**
     * Gets as iD
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\IDType|null
     */
    public function getID()
    {
        return $this->iD;
    }
    /**
     * Sets a new iD
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\IDType $iD
     * @return self
     */
    public function setID(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\IDType $iD)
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
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType|null
     */
    public function getIssueDateTime()
    {
        return $this->issueDateTime;
    }
    /**
     * Sets a new issueDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType $issueDateTime
     * @return self
     */
    public function setIssueDateTime(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType $issueDateTime)
    {
        $this->issueDateTime = $issueDateTime;
        return $this;
    }
    /**
     * Adds as includedNote
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\NoteType $includedNote
     */
    public function addToIncludedNote(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\NoteType $includedNote)
    {
        $this->includedNote[] = $includedNote;
        return $this;
    }
    /**
     * isset includedNote
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetIncludedNote($index)
    {
        return isset($this->includedNote[$index]);
    }
    /**
     * unset includedNote
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetIncludedNote($index)
    {
        unset($this->includedNote[$index]);
    }
    /**
     * Gets as includedNote
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\NoteType[]
     */
    public function getIncludedNote()
    {
        return $this->includedNote;
    }
    /**
     * Sets a new includedNote
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\NoteType[]|null $includedNote
     * @return self
     */
    public function setIncludedNote(?array $includedNote = null)
    {
        $this->includedNote = $includedNote;
        return $this;
    }
}
