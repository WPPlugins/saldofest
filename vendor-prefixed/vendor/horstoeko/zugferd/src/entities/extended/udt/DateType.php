<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt;

/**
 * Class representing DateType
 *
 * XSD Type: DateType
 */
class DateType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateType\DateStringAType|null $dateString
     */
    private $dateString = null;
    /**
     * Gets as dateString
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateType\DateStringAType|null
     */
    public function getDateString()
    {
        return $this->dateString;
    }
    /**
     * Sets a new dateString
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateType\DateStringAType|null $dateString
     * @return self
     */
    public function setDateString(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateType\DateStringAType $dateString = null)
    {
        $this->dateString = $dateString;
        return $this;
    }
}
