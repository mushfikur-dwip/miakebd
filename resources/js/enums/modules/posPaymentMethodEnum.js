const posPaymentMethodEnum = Object.freeze({
    CASH          : 5,
    CARD          : 10,
    MOBILE_BANKING: 15,
    OTHER         : 20,
    // Paid by more than one of the above; the parts travel as pos_payments.
    SPLIT         : 25
});
export default posPaymentMethodEnum;