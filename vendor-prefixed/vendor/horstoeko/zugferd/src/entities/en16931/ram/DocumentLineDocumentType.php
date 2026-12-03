<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing DocumentLineDocumentType
 *
 * XSD Type: DocumentLineDocumentType
 */
class DocumentLineDocumentType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\IDType|null $lineID
     */
    private $lineID = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\NoteType|null $includedNote
     */
    private $includedNote = null;
    /**
     * Gets as lineID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\IDType|null
     */
    public function getLineID()
    {
        return $this->lineID;
    }
    /**
     * Sets a new lineID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\IDType $lineID
     * @return self
     */
    public function setLineID(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\IDType $lineID)
    {
        $this->lineID = $lineID;
        return $this;
    }
    /**
     * Gets as includedNote
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\NoteType|null
     */
    public function getIncludedNote()
    {
        return $this->includedNote;
    }
    /**
     * Sets a new includedNote
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\NoteType|null $includedNote
     * @return self
     */
    public function setIncludedNote(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\NoteType $includedNote = null)
    {
        $this->includedNote = $includedNote;
        return $this;
    }
}
