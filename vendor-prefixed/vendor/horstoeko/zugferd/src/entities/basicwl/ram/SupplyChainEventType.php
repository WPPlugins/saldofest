<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram;

/**
 * Class representing SupplyChainEventType
 *
 * XSD Type: SupplyChainEventType
 */
class SupplyChainEventType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\DateTimeType|null $occurrenceDateTime
     */
    private $occurrenceDateTime = null;
    /**
     * Gets as occurrenceDateTime
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\DateTimeType|null
     */
    public function getOccurrenceDateTime()
    {
        return $this->occurrenceDateTime;
    }
    /**
     * Sets a new occurrenceDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\DateTimeType $occurrenceDateTime
     * @return self
     */
    public function setOccurrenceDateTime(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\DateTimeType $occurrenceDateTime)
    {
        $this->occurrenceDateTime = $occurrenceDateTime;
        return $this;
    }
}
