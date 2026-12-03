<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\qdt;

/**
 * Class representing FormattedDateTimeType
 *
 * XSD Type: FormattedDateTimeType
 */
class FormattedDateTimeType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\qdt\FormattedDateTimeType\DateTimeStringAType|null $dateTimeString
     */
    private $dateTimeString = null;
    /**
     * Gets as dateTimeString
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\qdt\FormattedDateTimeType\DateTimeStringAType|null
     */
    public function getDateTimeString()
    {
        return $this->dateTimeString;
    }
    /**
     * Sets a new dateTimeString
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\qdt\FormattedDateTimeType\DateTimeStringAType $dateTimeString
     * @return self
     */
    public function setDateTimeString(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\qdt\FormattedDateTimeType\DateTimeStringAType $dateTimeString)
    {
        $this->dateTimeString = $dateTimeString;
        return $this;
    }
}
