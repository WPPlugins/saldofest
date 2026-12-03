<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing NoteType
 *
 * XSD Type: NoteType
 */
class NoteType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null $contentCode
     */
    private $contentCode = null;
    /**
     * @var string|null $content
     */
    private $content = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null $subjectCode
     */
    private $subjectCode = null;
    /**
     * Gets as contentCode
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null
     */
    public function getContentCode()
    {
        return $this->contentCode;
    }
    /**
     * Sets a new contentCode
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null $contentCode
     * @return self
     */
    public function setContentCode(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType $contentCode = null)
    {
        $this->contentCode = $contentCode;
        return $this;
    }
    /**
     * Gets as content
     *
     * @return string|null
     */
    public function getContent()
    {
        return $this->content;
    }
    /**
     * Sets a new content
     *
     * @param  string $content
     * @return self
     */
    public function setContent($content)
    {
        $this->content = $content;
        return $this;
    }
    /**
     * Gets as subjectCode
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null
     */
    public function getSubjectCode()
    {
        return $this->subjectCode;
    }
    /**
     * Sets a new subjectCode
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null $subjectCode
     * @return self
     */
    public function setSubjectCode(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType $subjectCode = null)
    {
        $this->subjectCode = $subjectCode;
        return $this;
    }
}
