<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt;

/**
 * Class representing DateTimeType
 *
 * XSD Type: DateTimeType
 */
class DateTimeType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType\DateTimeStringAType|null $dateTimeString
     */
    private $dateTimeString = null;
    /**
     * Gets as dateTimeString
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType\DateTimeStringAType|null
     */
    public function getDateTimeString()
    {
        return $this->dateTimeString;
    }
    /**
     * Sets a new dateTimeString
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType\DateTimeStringAType|null $dateTimeString
     * @return self
     */
    public function setDateTimeString(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\DateTimeType\DateTimeStringAType $dateTimeString = null)
    {
        $this->dateTimeString = $dateTimeString;
        return $this;
    }
}
