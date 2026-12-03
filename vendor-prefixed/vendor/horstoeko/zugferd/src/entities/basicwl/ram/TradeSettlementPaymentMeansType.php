<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram;

/**
 * Class representing TradeSettlementPaymentMeansType
 *
 * XSD Type: TradeSettlementPaymentMeansType
 */
class TradeSettlementPaymentMeansType
{
    /**
     * @var string|null $typeCode
     */
    private $typeCode = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\DebtorFinancialAccountType|null $payerPartyDebtorFinancialAccount
     */
    private $payerPartyDebtorFinancialAccount = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\CreditorFinancialAccountType|null $payeePartyCreditorFinancialAccount
     */
    private $payeePartyCreditorFinancialAccount = null;
    /**
     * Gets as typeCode
     *
     * @return string|null
     */
    public function getTypeCode()
    {
        return $this->typeCode;
    }
    /**
     * Sets a new typeCode
     *
     * @param  string $typeCode
     * @return self
     */
    public function setTypeCode($typeCode)
    {
        $this->typeCode = $typeCode;
        return $this;
    }
    /**
     * Gets as payerPartyDebtorFinancialAccount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\DebtorFinancialAccountType|null
     */
    public function getPayerPartyDebtorFinancialAccount()
    {
        return $this->payerPartyDebtorFinancialAccount;
    }
    /**
     * Sets a new payerPartyDebtorFinancialAccount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\DebtorFinancialAccountType|null $payerPartyDebtorFinancialAccount
     * @return self
     */
    public function setPayerPartyDebtorFinancialAccount(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\DebtorFinancialAccountType $payerPartyDebtorFinancialAccount = null)
    {
        $this->payerPartyDebtorFinancialAccount = $payerPartyDebtorFinancialAccount;
        return $this;
    }
    /**
     * Gets as payeePartyCreditorFinancialAccount
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\CreditorFinancialAccountType|null
     */
    public function getPayeePartyCreditorFinancialAccount()
    {
        return $this->payeePartyCreditorFinancialAccount;
    }
    /**
     * Sets a new payeePartyCreditorFinancialAccount
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\CreditorFinancialAccountType|null $payeePartyCreditorFinancialAccount
     * @return self
     */
    public function setPayeePartyCreditorFinancialAccount(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram\CreditorFinancialAccountType $payeePartyCreditorFinancialAccount = null)
    {
        $this->payeePartyCreditorFinancialAccount = $payeePartyCreditorFinancialAccount;
        return $this;
    }
}
