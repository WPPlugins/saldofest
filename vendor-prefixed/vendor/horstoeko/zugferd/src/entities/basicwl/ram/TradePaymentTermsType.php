<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram;

/**
 * Class representing TradePaymentTermsType
 *
 * XSD Type: TradePaymentTermsType
 */
class TradePaymentTermsType
{
    /**
     * @var string|null $description
     */
    private $description = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\DateTimeType|null $dueDateDateTime
     */
    private $dueDateDateTime = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null $directDebitMandateID
     */
    private $directDebitMandateID = null;
    /**
     * Gets as description
     *
     * @return string|null
     */
    public function getDescription()
    {
        return $this->description;
    }
    /**
     * Sets a new description
     *
     * @param  string $description
     * @return self
     */
    public function setDescription($description)
    {
        $this->description = $description;
        return $this;
    }
    /**
     * Gets as dueDateDateTime
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\DateTimeType|null
     */
    public function getDueDateDateTime()
    {
        return $this->dueDateDateTime;
    }
    /**
     * Sets a new dueDateDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\DateTimeType|null $dueDateDateTime
     * @return self
     */
    public function setDueDateDateTime(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\DateTimeType $dueDateDateTime = null)
    {
        $this->dueDateDateTime = $dueDateDateTime;
        return $this;
    }
    /**
     * Gets as directDebitMandateID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null
     */
    public function getDirectDebitMandateID()
    {
        return $this->directDebitMandateID;
    }
    /**
     * Sets a new directDebitMandateID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null $directDebitMandateID
     * @return self
     */
    public function setDirectDebitMandateID(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType $directDebitMandateID = null)
    {
        $this->directDebitMandateID = $directDebitMandateID;
        return $this;
    }
}
