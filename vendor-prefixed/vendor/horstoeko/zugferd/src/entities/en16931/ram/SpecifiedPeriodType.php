<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing SpecifiedPeriodType
 *
 * XSD Type: SpecifiedPeriodType
 */
class SpecifiedPeriodType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType|null $startDateTime
     */
    private $startDateTime = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType|null $endDateTime
     */
    private $endDateTime = null;
    /**
     * Gets as startDateTime
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType|null
     */
    public function getStartDateTime()
    {
        return $this->startDateTime;
    }
    /**
     * Sets a new startDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType|null $startDateTime
     * @return self
     */
    public function setStartDateTime(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType $startDateTime = null)
    {
        $this->startDateTime = $startDateTime;
        return $this;
    }
    /**
     * Gets as endDateTime
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType|null
     */
    public function getEndDateTime()
    {
        return $this->endDateTime;
    }
    /**
     * Sets a new endDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType|null $endDateTime
     * @return self
     */
    public function setEndDateTime(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType $endDateTime = null)
    {
        $this->endDateTime = $endDateTime;
        return $this;
    }
}
