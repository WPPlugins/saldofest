<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing DocumentLineDocumentType
 *
 * XSD Type: DocumentLineDocumentType
 */
class DocumentLineDocumentType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $lineID
     */
    private $lineID = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $parentLineID
     */
    private $parentLineID = null;
    /**
     * @var string|null $lineStatusCode
     */
    private $lineStatusCode = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null $lineStatusReasonCode
     */
    private $lineStatusReasonCode = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\NoteType[] $includedNote
     */
    private $includedNote = [];
    /**
     * Gets as lineID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getLineID()
    {
        return $this->lineID;
    }
    /**
     * Sets a new lineID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $lineID
     * @return self
     */
    public function setLineID(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $lineID)
    {
        $this->lineID = $lineID;
        return $this;
    }
    /**
     * Gets as parentLineID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getParentLineID()
    {
        return $this->parentLineID;
    }
    /**
     * Sets a new parentLineID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $parentLineID
     * @return self
     */
    public function setParentLineID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $parentLineID = null)
    {
        $this->parentLineID = $parentLineID;
        return $this;
    }
    /**
     * Gets as lineStatusCode
     *
     * @return string|null
     */
    public function getLineStatusCode()
    {
        return $this->lineStatusCode;
    }
    /**
     * Sets a new lineStatusCode
     *
     * @param  string $lineStatusCode
     * @return self
     */
    public function setLineStatusCode($lineStatusCode)
    {
        $this->lineStatusCode = $lineStatusCode;
        return $this;
    }
    /**
     * Gets as lineStatusReasonCode
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null
     */
    public function getLineStatusReasonCode()
    {
        return $this->lineStatusReasonCode;
    }
    /**
     * Sets a new lineStatusReasonCode
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null $lineStatusReasonCode
     * @return self
     */
    public function setLineStatusReasonCode(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType $lineStatusReasonCode = null)
    {
        $this->lineStatusReasonCode = $lineStatusReasonCode;
        return $this;
    }
    /**
     * Adds as includedNote
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\NoteType $includedNote
     */
    public function addToIncludedNote(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\NoteType $includedNote)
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
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\NoteType[]
     */
    public function getIncludedNote()
    {
        return $this->includedNote;
    }
    /**
     * Sets a new includedNote
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\NoteType[]|null $includedNote
     * @return self
     */
    public function setIncludedNote(?array $includedNote = null)
    {
        $this->includedNote = $includedNote;
        return $this;
    }
}
