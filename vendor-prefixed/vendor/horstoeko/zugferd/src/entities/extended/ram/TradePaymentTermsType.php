<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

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
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateTimeType|null $dueDateDateTime
     */
    private $dueDateDateTime = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $directDebitMandateID
     */
    private $directDebitMandateID = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $partialPaymentAmount
     */
    private $partialPaymentAmount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePaymentPenaltyTermsType|null $applicableTradePaymentPenaltyTerms
     */
    private $applicableTradePaymentPenaltyTerms = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePaymentDiscountTermsType|null $applicableTradePaymentDiscountTerms
     */
    private $applicableTradePaymentDiscountTerms = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $payeeTradeParty
     */
    private $payeeTradeParty = null;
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
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateTimeType|null
     */
    public function getDueDateDateTime()
    {
        return $this->dueDateDateTime;
    }
    /**
     * Sets a new dueDateDateTime
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateTimeType|null $dueDateDateTime
     * @return self
     */
    public function setDueDateDateTime(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\DateTimeType $dueDateDateTime = null)
    {
        $this->dueDateDateTime = $dueDateDateTime;
        return $this;
    }
    /**
     * Gets as directDebitMandateID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getDirectDebitMandateID()
    {
        return $this->directDebitMandateID;
    }
    /**
     * Sets a new directDebitMandateID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $directDebitMandateID
     * @return self
     */
    public function setDirectDebitMandateID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $directDebitMandateID = null)
    {
        $this->directDebitMandateID = $directDebitMandateID;
        return $this;
    }
    /**
     * Gets as partialPaymentAmount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null
     */
    public function getPartialPaymentAmount()
    {
        return $this->partialPaymentAmount;
    }
    /**
     * Sets a new partialPaymentAmount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType|null $partialPaymentAmount
     * @return self
     */
    public function setPartialPaymentAmount(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\AmountType $partialPaymentAmount = null)
    {
        $this->partialPaymentAmount = $partialPaymentAmount;
        return $this;
    }
    /**
     * Gets as applicableTradePaymentPenaltyTerms
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePaymentPenaltyTermsType|null
     */
    public function getApplicableTradePaymentPenaltyTerms()
    {
        return $this->applicableTradePaymentPenaltyTerms;
    }
    /**
     * Sets a new applicableTradePaymentPenaltyTerms
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePaymentPenaltyTermsType|null $applicableTradePaymentPenaltyTerms
     * @return self
     */
    public function setApplicableTradePaymentPenaltyTerms(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePaymentPenaltyTermsType $applicableTradePaymentPenaltyTerms = null)
    {
        $this->applicableTradePaymentPenaltyTerms = $applicableTradePaymentPenaltyTerms;
        return $this;
    }
    /**
     * Gets as applicableTradePaymentDiscountTerms
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePaymentDiscountTermsType|null
     */
    public function getApplicableTradePaymentDiscountTerms()
    {
        return $this->applicableTradePaymentDiscountTerms;
    }
    /**
     * Sets a new applicableTradePaymentDiscountTerms
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePaymentDiscountTermsType|null $applicableTradePaymentDiscountTerms
     * @return self
     */
    public function setApplicableTradePaymentDiscountTerms(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePaymentDiscountTermsType $applicableTradePaymentDiscountTerms = null)
    {
        $this->applicableTradePaymentDiscountTerms = $applicableTradePaymentDiscountTerms;
        return $this;
    }
    /**
     * Gets as payeeTradeParty
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null
     */
    public function getPayeeTradeParty()
    {
        return $this->payeeTradeParty;
    }
    /**
     * Sets a new payeeTradeParty
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType|null $payeeTradeParty
     * @return self
     */
    public function setPayeeTradeParty(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradePartyType $payeeTradeParty = null)
    {
        $this->payeeTradeParty = $payeeTradeParty;
        return $this;
    }
}
